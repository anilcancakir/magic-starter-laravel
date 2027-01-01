<?php

namespace AnilcanCakir\MagicStarter\Tests\Support\AiRuns;

use AnilcanCakir\MagicStarter\Contracts\DiscardsAiRuns;
use AnilcanCakir\MagicStarter\Contracts\RecordsAiRuns;
use AnilcanCakir\MagicStarter\Enums\AiCostSource;
use AnilcanCakir\MagicStarter\Enums\AiRunStatus;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Models\AiRun;
use AnilcanCakir\MagicStarter\Models\AiRunAttempt;
use AnilcanCakir\MagicStarter\Support\AiRuns\AiRunAttemptData;
use AnilcanCakir\MagicStarter\Support\AiRuns\AiRunOutcome;
use AnilcanCakir\MagicStarter\Support\AiRuns\AiRunRecorder;
use AnilcanCakir\MagicStarter\Support\AiRuns\AiRunStart;
use AnilcanCakir\MagicStarter\Support\AiRuns\AiUsage;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * Whose texts the run log keeps: every text handed over holds the word below, so a path that forgets to mask
 * shows it in the stored rows.
 */
class AiRunTextsTest extends TestCase
{
    private const PERSONAL = 'marzipan';

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::reset();

        foreach (['create_ai_runs_table', 'create_ai_run_attempts_table'] as $migration) {
            (require __DIR__ . "/../../../database/migrations/{$migration}.php")->up();
        }

        config(['magic-starter.features' => [Features::aiRuns()]]);
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();

        parent::tearDown();
    }

    public function test_a_feature_whose_texts_are_not_kept_stores_none_of_them_and_keeps_the_rest(): void
    {
        $this->keepAllBut('diary.coach');

        $run = $this->record('diary.coach');

        $this->assertMasked($run);
    }

    public function test_the_texts_of_another_feature_are_stored_as_before(): void
    {
        $this->keepAllBut('diary.coach');

        $this->assertKept($this->record('incident.analysis'));
    }

    public function test_without_a_rule_every_text_is_stored_and_no_run_is_read(): void
    {
        $run = $this->start('diary.coach');
        $this->app->forgetInstance(RecordsAiRuns::class);
        DB::enableQueryLog();

        $this->attempt($run);

        $this->assertSame([], $this->featureReads());
        $this->finish($run);
        $this->assertKept($run);
    }

    public function test_a_recorder_made_anew_between_start_and_finish_reads_the_feature_once(): void
    {
        $this->keepAllBut('diary.coach');
        $masked = $this->start('diary.coach');
        $kept = $this->start('incident.analysis');

        $this->app->forgetInstance(RecordsAiRuns::class);
        DB::enableQueryLog();

        foreach ([$masked, $kept] as $run) {
            $this->attempt($run);
            $this->finish($run);
        }

        $this->assertCount(2, $this->featureReads());
        $this->assertMasked($masked);
        $this->assertKept($kept);
    }

    public function test_a_run_this_process_opened_is_not_read_again(): void
    {
        $this->keepAllBut('diary.coach');
        DB::enableQueryLog();

        $this->record('diary.coach');

        $this->assertSame([], $this->featureReads());
    }

    public function test_a_hit_is_masked_like_a_start(): void
    {
        $this->keepAllBut('diary.coach');
        $source = $this->start('diary.coach');

        $run = $this->recorder()->hit($this->opening('diary.coach'), $source);

        $row = AiRun::query()->findOrFail($run);
        $this->assertSame('[masked]', $row->input);
        $this->assertSame([], $row->context);
        $this->assertStringNotContainsString(self::PERSONAL, $this->stored());
    }

    /**
     * @return array<string, array{\Closure}>
     */
    public static function brokenRules(): array
    {
        return [
            'it throws' => [static fn (string $feature): bool => throw new RuntimeException('No list.')],
            'it answers no boolean' => [static fn (string $feature): mixed => null],
        ];
    }

    #[DataProvider('brokenRules')]
    public function test_a_rule_that_does_not_answer_masks_and_the_call_goes_on(\Closure $rule): void
    {
        Exceptions::fake();
        MagicStarter::keepAiRunTextsUsing($rule);

        $this->assertMasked($this->record('incident.analysis'));
    }

    public function test_a_throw_of_the_rule_is_reported(): void
    {
        Exceptions::fake();
        MagicStarter::keepAiRunTextsUsing(static fn (string $feature): bool => throw new RuntimeException('No list.'));

        $this->start('incident.analysis');

        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_a_value_the_host_did_not_give_stays_null(): void
    {
        MagicStarter::keepAiRunTextsUsing(static fn (string $feature): bool => false);
        $recorder = $this->recorder();

        $run = $recorder->start(new AiRunStart(feature: 'diary.coach'));
        $recorder->attempt($run, new AiRunAttemptData(1, 'acme', null, AiRunStatus::SUCCEEDED, toolCalls: [
            ['name' => 'lookup', 'arguments' => null, 'result' => null],
        ]));
        $recorder->finish($run, new AiRunOutcome(AiRunStatus::SUCCEEDED));

        $row = AiRun::query()->findOrFail($run);
        $attempt = AiRunAttempt::query()->sole();
        $this->assertNull($row->input);
        $this->assertNull($row->output);
        $this->assertNull($row->error_message);
        $this->assertNull($attempt->error_message);
        $this->assertSame([['name' => 'lookup', 'arguments' => null, 'result' => null]], $attempt->tool_calls);
    }

    public function test_a_feature_that_cannot_be_read_masks_and_leaves_the_host_transaction_alive(): void
    {
        $this->keepAllBut('diary.coach');
        $run = $this->start('incident.analysis');
        $this->app->forgetInstance(RecordsAiRuns::class);
        Log::spy();
        DB::connection()->beforeExecuting(static function (string $query): void {
            if (str_starts_with($query, 'select "feature"')) {
                throw new PDOException('connection lost');
            }
        });

        DB::transaction(function () use ($run): void {
            $this->attempt($run);
            $this->finish($run);
        });

        Log::shouldHaveReceived('error');
        $this->assertSame('[masked]', AiRun::query()->findOrFail($run)->output);
        $this->assertSame('[masked]', AiRunAttempt::query()->sole()->error_message);
    }

    /**
     * PostgreSQL refuses the key itself, and without a savepoint around the read it would then refuse every
     * later statement of the caller.
     */
    public function test_a_key_the_database_refuses_leaves_the_callers_transaction_usable(): void
    {
        MagicStarter::keepAiRunTextsUsing(static fn (string $feature): bool => true);

        DB::transaction(function (): void {
            $this->finish('no-such-key');
            $this->start('incident.analysis');
        });

        $this->assertSame(1, AiRun::query()->count());
    }

    public function test_an_attempt_of_a_run_whose_row_is_gone_is_masked(): void
    {
        MagicStarter::keepAiRunTextsUsing(static fn (string $feature): bool => true);
        $run = $this->start('incident.analysis');
        $this->app->forgetInstance(RecordsAiRuns::class);
        Schema::withoutForeignKeyConstraints(function () use ($run): void {
            AiRun::query()->whereKey($run)->toBase()->delete();
            $this->attempt($run);
        });

        $this->assertStringNotContainsString(self::PERSONAL, $this->stored());
    }

    public function test_a_finished_and_a_discarded_run_are_forgotten(): void
    {
        $this->keepAllBut('diary.coach');
        $recorder = $this->recorder();
        $this->assertInstanceOf(DiscardsAiRuns::class, $recorder);

        $finished = $this->record('diary.coach');
        $discarded = $this->start('incident.analysis');
        $recorder->discard($discarded);
        DB::enableQueryLog();

        $this->finish($finished);
        $this->finish($discarded);

        $this->assertCount(2, $this->featureReads());
        $this->assertMasked($finished);
    }

    public function test_runs_that_are_never_finished_are_remembered_up_to_a_bound_and_read_after_it(): void
    {
        $this->keepAllBut('diary.coach');
        $first = $this->start('diary.coach');

        for ($opened = 0; $opened < AiRunRecorder::REMEMBERED_RUNS; $opened++) {
            $last = $this->start('incident.analysis');
        }

        DB::enableQueryLog();
        $this->attempt($last);
        $this->assertCount(0, $this->featureReads());

        $this->attempt($first);
        $this->finish($first);

        $this->assertCount(1, $this->featureReads());
        $this->assertMasked($first);
    }

    private function keepAllBut(string $feature): void
    {
        MagicStarter::keepAiRunTextsUsing(static fn (string $asked): bool => $asked !== $feature);
    }

    private function record(string $feature): int|string
    {
        $run = $this->start($feature);
        $this->attempt($run);
        $this->finish($run);

        return $run;
    }

    private function start(string $feature): int|string
    {
        $run = $this->recorder()->start($this->opening($feature));
        $this->assertNotNull($run);

        return $run;
    }

    private function opening(string $feature): AiRunStart
    {
        return new AiRunStart(
            feature: $feature,
            promptHash: str_repeat('a', 64),
            model: 'acme-1',
            instructions: 'You are a coach.',
            input: 'I ate marzipan.',
            context: ['diary' => 'marzipan, twice', 'marzipan' => 'a key can be personal too'],
            tools: ['lookup_food'],
        );
    }

    private function attempt(int|string $run): void
    {
        $this->recorder()->attempt($run, new AiRunAttemptData(
            attempt: 1,
            provider: 'acme',
            model: 'acme-1',
            status: AiRunStatus::FAILED,
            finishReason: 'length',
            errorClass: 'LengthException',
            errorMessage: 'The model stopped after marzipan.',
            usage: new AiUsage(inputTokens: 100, outputTokens: 20, cacheReadTokens: 40),
            costUsd: '0.0042',
            costSource: AiCostSource::PROVIDER,
            durationMs: 300,
            toolCalls: [
                ['name' => 'lookup_food', 'arguments' => ['marzipan' => 1], 'result' => ['food' => 'marzipan']],
                ['name' => 'save_note', 'arguments' => 'marzipan', 'result' => null],
            ],
        ));
    }

    private function finish(int|string $run): void
    {
        $this->recorder()->finish($run, new AiRunOutcome(
            status: AiRunStatus::FAILED,
            output: 'Less marzipan, please.',
            structured: ['advice' => 'less marzipan'],
            errorClass: 'LengthException',
            errorMessage: 'Cut off at marzipan.',
            durationMs: 400,
        ));
    }

    private function assertMasked(int|string $run): void
    {
        $row = AiRun::query()->findOrFail($run);
        $attempt = AiRunAttempt::query()->where('ai_run_id', $run)->sole();

        $this->assertStringNotContainsString(self::PERSONAL, (string) json_encode([
            $row->getAttributes(),
            $attempt->getAttributes(),
        ]));
        $this->assertSame(['[masked]', '[masked]', '[masked]', [], null], [
            $row->input,
            $row->output,
            $row->error_message,
            $row->context,
            $row->structured,
        ]);
        $this->assertSame('[masked]', $attempt->error_message);
        $this->assertSame([
            ['name' => 'lookup_food', 'arguments' => '[masked]', 'result' => '[masked]'],
            ['name' => 'save_note', 'arguments' => '[masked]', 'result' => null],
        ], $attempt->tool_calls);

        $this->assertSame(['lookup_food'], $row->tools);
        $this->assertSame('You are a coach.', $row->instructions);
        $this->assertSame(str_repeat('a', 64), $row->prompt_hash);
        $this->assertSame('acme-1', $row->model);
        $this->assertSame('LengthException', $row->error_class);
        $this->assertSame([100, 20, 40, '0.00420000', 400], [
            $row->input_tokens,
            $row->output_tokens,
            $row->cache_read_tokens,
            $row->cost_usd,
            $row->duration_ms,
        ]);
        $this->assertSame('length', $attempt->finish_reason);
    }

    private function assertKept(int|string $run): void
    {
        $row = AiRun::query()->findOrFail($run);
        $attempt = AiRunAttempt::query()->where('ai_run_id', $run)->sole();

        $this->assertSame('I ate marzipan.', $row->input);
        $this->assertSame('marzipan, twice', $row->context['diary'] ?? null);
        $this->assertSame('Less marzipan, please.', $row->output);
        $this->assertSame(['advice' => 'less marzipan'], $row->structured);
        $this->assertSame('Cut off at marzipan.', $row->error_message);
        $this->assertSame('The model stopped after marzipan.', $attempt->error_message);
        $this->assertSame(['food' => 'marzipan'], $attempt->tool_calls[0]['result'] ?? null);
    }

    /**
     * Everything both tables hold, as one text.
     */
    private function stored(): string
    {
        return (string) json_encode([
            DB::table('ai_runs')->get(),
            DB::table('ai_run_attempts')->get(),
        ]);
    }

    /**
     * @return list<string>
     */
    private function featureReads(): array
    {
        return array_values(array_filter(
            array_column(DB::getQueryLog(), 'query'),
            static fn (string $query): bool => str_starts_with($query, 'select "feature"'),
        ));
    }

    private function recorder(): RecordsAiRuns
    {
        return $this->app->make(RecordsAiRuns::class);
    }
}
