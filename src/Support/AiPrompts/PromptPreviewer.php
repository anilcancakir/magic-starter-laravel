<?php

namespace AnilcanCakir\MagicStarter\Support\AiPrompts;

use AnilcanCakir\MagicStarter\Contracts\DiscardsAiRuns;
use AnilcanCakir\MagicStarter\Contracts\PreviewsPrompts;
use AnilcanCakir\MagicStarter\Contracts\RecordsAiRuns;
use AnilcanCakir\MagicStarter\Enums\AiPromptSource;
use AnilcanCakir\MagicStarter\Enums\AiRunStatus;
use AnilcanCakir\MagicStarter\Support\AiRuns\AiRunOutcome;
use AnilcanCakir\MagicStarter\Support\AiRuns\AiRunStart;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;
use Throwable;

/**
 * Tries an unsaved prompt body through the host's {@see PreviewsPrompts}, around which it puts
 * what the package owes: the checks of a save, a limit per staff member, and one run in the log.
 *
 * The sample input reaches the host and, while ai-runs is on, that run; it is stored nowhere else.
 */
final class PromptPreviewer
{
    /**
     * The longest sample input a preview accepts, in characters.
     */
    public const MAX_SAMPLE_LENGTH = 8000;

    /**
     * The hourly limit when a published config leaves `ai_prompts.previews_per_hour` out.
     */
    public const DEFAULT_PREVIEWS_PER_HOUR = 20;

    private const WINDOW_SECONDS = 3600;

    private const LOCK_SECONDS = 10;

    public function __construct(
        private readonly PromptRegistry $registry,
        private readonly PreviewsPrompts $host,
        private readonly RecordsAiRuns $runs,
        private readonly RateLimiter $limiter,
    ) {}

    /**
     * @param  array<string, mixed>  $input  What a save takes (`key`, `body`, `loaded_default_hash`) and the
     *                                       `sample_input`.
     *
     * @throws ValidationException When the save would refuse the body, the sample input is blank or too long, the
     *                             staff member's hour is used up, or the host refused or failed.
     */
    public function preview(Authenticatable $staff, #[SensitiveParameter] array $input): PromptPreview
    {
        // 1. Refuse before the limit is touched: a body nobody could save costs nothing.
        $definition = PromptOverrideInput::validate($this->registry, $input);
        $sampleInput = $this->sampleInput($input);

        // 2. Every accepted preview counts, a failed one too: the provider may have charged for it. One the
        //    host refuses gives its place back.
        $windowEndsAt = $this->countAgainstLimit($staff);

        // 3. The text a saved body would send.
        $prompt = new ResolvedPrompt(
            text: $input['body'] . "\n\n" . $definition->boundary(),
            source: AiPromptSource::PREVIEW,
            defaultHash: $definition->defaultHash(),
        );

        return $this->record($staff, $definition->key, $prompt, $sampleInput, $windowEndsAt);
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    private function sampleInput(array $input): string
    {
        $sampleInput = (string) ($input['sample_input'] ?? '');

        if (trim($sampleInput) === '') {
            throw PromptOverrideInput::refusal('sample_input', 'blank_sample');
        }

        if (mb_strlen($sampleInput) > self::MAX_SAMPLE_LENGTH) {
            throw PromptOverrideInput::refusal('sample_input', 'sample_too_long', [
                'max' => (string) self::MAX_SAMPLE_LENGTH,
            ]);
        }

        return $sampleInput;
    }

    /**
     * Decides on the count after its own increment, so two requests racing the last one cannot both win.
     *
     * @return int When the hour that holds the place ends, as a Unix timestamp.
     *
     * @throws ValidationException
     */
    private function countAgainstLimit(Authenticatable $staff): int
    {
        $limit = (int) config('magic-starter.ai_prompts.previews_per_hour', self::DEFAULT_PREVIEWS_PER_HOUR);

        return $this->underLimiterLock($staff, function (string $key) use ($limit): int {
            if ($this->limiter->hit($key, self::WINDOW_SECONDS) <= $limit) {
                return Carbon::now()->getTimestamp() + $this->limiter->availableIn($key);
            }

            $minutes = max(1, (int) ceil($this->limiter->availableIn($key) / 60));

            // A preview turned away holds no place, or one the host refuses later would free none.
            $this->uncount($key);

            throw PromptOverrideInput::refusal('sample_input', 'preview_limit', [
                'limit' => (string) $limit,
                'minutes' => (string) $minutes,
            ]);
        });
    }

    /**
     * Take one preview off the count. The last one ends the hour with it, so the next preview starts a new one;
     * without a lock the hour stays, because clearing it could erase a preview counted since the read.
     */
    private function uncount(string $key): void
    {
        if ((int) $this->limiter->attempts($key) > 1 || ! $this->limiterStore() instanceof LockProvider) {
            // Laravel stores a count that lands on one anew, for the seconds given here.
            $this->limiter->decrement($key, max(1, $this->limiter->availableIn($key)));

            return;
        }

        $this->limiter->clear($key);
    }

    /**
     * Change a staff member's count under a lock of the limiter's store: the file store does it in two steps.
     *
     * @template TResult
     *
     * @param  Closure(string): TResult  $change  Takes the limiter's key.
     * @return TResult
     */
    private function underLimiterLock(Authenticatable $staff, Closure $change): mixed
    {
        $key = 'magic-starter:ai-prompt-previews:' . $staff->getAuthIdentifier();
        $store = $this->limiterStore();

        // Not every store has locks (APC, session); those count without one.
        if (! $store instanceof LockProvider) {
            return $change($key);
        }

        return $store->lock($key . ':lock', self::LOCK_SECONDS)->block(
            self::LOCK_SECONDS,
            static fn () => $change($key),
        );
    }

    private function limiterStore(): Store
    {
        return Cache::store(config('cache.limiter'))->getStore();
    }

    /**
     * Call the host inside one run of the log. The recorder writes nothing while ai-runs is off.
     *
     * A failure keeps its class on the run but not its message, which the panel's run view would show.
     * The texts are sensitive parameters because a report may carry the arguments of its frames.
     *
     * @throws ValidationException
     */
    private function record(
        Authenticatable $staff,
        string $key,
        #[SensitiveParameter]
        ResolvedPrompt $prompt,
        #[SensitiveParameter]
        string $sampleInput,
        int $windowEndsAt,
    ): PromptPreview {
        $began = hrtime(true);

        $run = $this->runs->start(new AiRunStart(
            feature: $key,
            source: $prompt->source,
            promptHash: $prompt->hash,
            instructions: $prompt->text,
            input: $sampleInput,
        ));

        try {
            $preview = $this->host->preview($staff, $key, $prompt->text, $sampleInput);
        } catch (PromptPreviewRefused $refusal) {
            $this->withdraw($staff, $run, $refusal, $began, $windowEndsAt);

            throw ValidationException::withMessages(['sample_input' => $refusal->getMessage()]);
        } catch (Throwable $exception) {
            report(new PromptPreviewFailed($key, $exception));

            $this->runs->finish($run, new AiRunOutcome(
                status: AiRunStatus::FAILED,
                errorClass: $exception::class,
                durationMs: $this->elapsedMs($began),
            ));

            throw PromptOverrideInput::refusal('sample_input', 'preview_failed');
        }

        foreach ($preview->attempts as $attempt) {
            $this->runs->attempt($run, $attempt);
        }

        $this->runs->finish($run, new AiRunOutcome(
            status: AiRunStatus::SUCCEEDED,
            output: $preview->text,
            durationMs: $this->elapsedMs($began),
        ));

        return $preview->recordedAs($run);
    }

    /**
     * Undo what a preview the host refused has left: its open run and its place in the hour. A recorder of
     * the host's own that cannot discard a run gets it closed, so it does not stay open for ever.
     */
    private function withdraw(
        Authenticatable $staff,
        int|string|null $run,
        PromptPreviewRefused $refusal,
        int $began,
        int $windowEndsAt,
    ): void {
        if ($this->runs instanceof DiscardsAiRuns) {
            $this->runs->discard($run);
        } else {
            $this->runs->finish($run, new AiRunOutcome(
                status: AiRunStatus::FAILED,
                errorClass: $refusal::class,
                durationMs: $this->elapsedMs($began),
            ));
        }

        $this->underLimiterLock($staff, function (string $key) use ($windowEndsAt): void {
            // The place went with its hour; the count is now of previews made since.
            if (Carbon::now()->getTimestamp() >= $windowEndsAt) {
                return;
            }

            $this->uncount($key);
        });
    }

    private function elapsedMs(int $began): int
    {
        return intdiv(hrtime(true) - $began, 1_000_000);
    }
}
