<?php

namespace AnilcanCakir\MagicStarter\Console;

use AnilcanCakir\MagicStarter\Enums\AiRunStatus;
use AnilcanCakir\MagicStarter\Models\AiRun;
use AnilcanCakir\MagicStarter\Models\AiRunAttempt;
use AnilcanCakir\MagicStarter\Support\AiRuns\AiRunPictureStore;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Blanks the bodies of the AI runs and attempts older than
 * `magic-starter.ai_runs.retention_days`, deletes their pictures and closes the runs that never finished.
 *
 * A row is never deleted and its metadata (feature, status, usage, cost,
 * durations, timestamps) is never touched: the pass only nulls the body columns
 * and stamps `bodies_pruned_at`, so spend and failure history outlive the
 * prompts. A run still `running` after `magic-starter.ai_runs.abandon_after_minutes`
 * has lost its caller and becomes `abandoned`, with its provider, model, usage
 * and cost folded from its attempts exactly as `finish()` would have, so its
 * spend still counts in every total.
 *
 * The pictures of a run go in a pass of their own, whatever `bodies_pruned_at` says: all of them once the
 * bodies are due, and each one earlier when its own expiry passed. An entry leaves the row only once its file
 * is gone, so a disk that fails is asked again by the next prune.
 *
 * The body pass writes in chunks of {@see self::CHUNK_SIZE} keys, so a log that
 * has grown for months is not rewritten by one statement that holds a table
 * lock for as long as it takes. The abandon pass reads the stale runs in chunks
 * of the same size and closes each with one UPDATE that still requires
 * `running`, so a run its caller finished meanwhile keeps its own outcome. A
 * table that does not exist is skipped, since the command can run before the
 * feature's migrations did.
 *
 * Both thresholds are read with code defaults, so a published `ai_runs` block
 * that leaves one out still prunes at 30 days and abandons after 30 minutes.
 *
 * Registered and scheduled hourly by the provider only while the ai-runs feature is on.
 */
class PruneAiRunsCommand extends Command
{
    public const NAME = 'magic-starter:ai-runs:prune';

    public const CHUNK_SIZE = 1000;

    public const DEFAULT_RETENTION_DAYS = 30;

    public const DEFAULT_ABANDON_AFTER_MINUTES = 30;

    private const RUN_BODIES = [
        'instructions',
        'input',
        'context',
        'tools',
        'output',
        'structured',
        'error_message',
    ];

    private const ATTEMPT_BODIES = [
        'tool_calls',
        'error_message',
    ];

    /**
     * @var string
     */
    protected $signature = self::NAME . ' {--days= : Days to keep bodies, at least 1, default is the retention}';

    /**
     * @var string
     */
    protected $description = 'Blank the bodies of old AI runs, delete their pictures and close the runs that never finished';

    /**
     * Blank the old bodies, close the abandoned runs and print how many of each.
     */
    public function handle(): int
    {
        // 1. At least one day, so an unset or zero value cannot blank every body at once.
        $days = max(1, (int) ($this->option('days')
            ?? config('magic-starter.ai_runs.retention_days', self::DEFAULT_RETENTION_DAYS)));
        $now = now();
        $cutoff = $now->copy()->subDays($days);

        $runs = new AiRun;
        $attempts = new AiRunAttempt;

        // 2. The attempts table is created after the runs table, so each is checked on its own.
        $hasRuns = $this->tableExists($runs);
        $hasAttempts = $this->tableExists($attempts);

        if ($hasRuns) {
            $this->blankBodies($runs, self::RUN_BODIES, $cutoff, $now, 'AI run', $days);
        }

        if ($hasAttempts) {
            $this->blankBodies($attempts, self::ATTEMPT_BODIES, $cutoff, $now, 'AI run attempt', $days);
        }

        // 3. A run whose caller died stays `running` forever unless it is closed here.
        if ($hasRuns) {
            $this->abandonStaleRuns($now, $hasAttempts);
        }

        // 4. Pictures are files, so they cannot go in the update that blanks the bodies. Last, so a row it cannot
        //    lock does not keep the stale runs open.
        if ($hasRuns) {
            $this->prunePictures($runs, $cutoff, $now);
        }

        return self::SUCCESS;
    }

    private function tableExists(Model $model): bool
    {
        $table = $model->getTable();

        if ($model->getConnection()->getSchemaBuilder()->hasTable($table)) {
            return true;
        }

        $this->components->info("Skipped pruning: {$table} does not exist.");

        return false;
    }

    /**
     * Null `$columns` on every row of `$model` created before `$cutoff` that is not blanked yet.
     *
     * Keys first, then update by key: an update with a limit is not portable across drivers.
     * Through the base query builder, so `updated_at` stays what the recorder wrote.
     *
     * @param  list<string>  $columns
     */
    private function blankBodies(
        Model $model,
        array $columns,
        Carbon $cutoff,
        Carbon $now,
        string $label,
        int $days,
    ): void {
        $blank = array_fill_keys($columns, null) + ['bodies_pruned_at' => $now];
        $blanked = 0;

        do {
            $keys = $model->newQuery()
                ->where('created_at', '<', $cutoff)
                ->whereNull('bodies_pruned_at')
                ->limit(self::CHUNK_SIZE)
                ->pluck($model->getKeyName());

            if ($keys->isNotEmpty()) {
                $blanked += $model->newQuery()->toBase()->whereIn($model->getKeyName(), $keys->all())->update($blank);
            }
        } while ($keys->count() === self::CHUNK_SIZE);

        $this->components->info(sprintf(
            'Blanked the bodies of %d %s older than %d days.',
            $blanked,
            Str::plural($label, $blanked),
            $days,
        ));
    }

    /**
     * Delete the files of the pictures that are due and take their entries out of the rows.
     */
    private function prunePictures(AiRun $runs, Carbon $cutoff, Carbon $now): void
    {
        if (! $runs->getConnection()->getSchemaBuilder()->hasColumn($runs->getTable(), 'pictures')) {
            return;
        }

        $deleted = 0;

        AiRun::query()
            ->select([$runs->getKeyName(), 'created_at', 'pictures'])
            ->whereNotNull('pictures')
            ->chunkById(self::CHUNK_SIZE, function (Collection $chunk) use ($cutoff, $now, &$deleted): void {
                foreach ($chunk as $run) {
                    $due = $run->created_at?->lt($cutoff) === true;
                    $gone = [];

                    foreach ($run->storedPictures() as $picture) {
                        $expired = $picture['expires_at'] !== null && $now->gte(Carbon::parse($picture['expires_at']));

                        if (($due || $expired) && AiRunPictureStore::delete($picture)) {
                            $gone[] = $picture['id'];
                        }
                    }

                    if ($gone !== []) {
                        $this->forgetPictures($run, $gone);
                        $deleted += count($gone);
                    }
                }
            });

        $this->components->info(sprintf(
            'Deleted %d AI run %s.',
            $deleted,
            Str::plural('picture', $deleted),
        ));
    }

    /**
     * Take the named entries out of the run's row, read again under a lock: `finish()` may have added some
     * meanwhile. `updated_at` stays what the recorder wrote.
     *
     * @param  list<string>  $ids
     */
    private function forgetPictures(AiRun $run, array $ids): void
    {
        $run->getConnection()->transaction(static function () use ($run, $ids): void {
            $fresh = AiRun::query()->lockForUpdate()->find($run->getKey());

            if ($fresh === null) {
                return;
            }

            $left = array_values(array_filter(
                $fresh->storedPictures(),
                static fn (array $picture): bool => ! in_array($picture['id'], $ids, true),
            ));

            $fresh->timestamps = false;
            $fresh->fill([
                'pictures' => $left === [] ? null : $left,
            ])->save();
        });
    }

    /**
     * Close the runs still `running` that started over the configured minutes
     * ago, folding each one's attempts the way `finish()` does.
     *
     * @param  bool  $hasAttempts  Whether the attempts table exists to fold from.
     */
    private function abandonStaleRuns(Carbon $now, bool $hasAttempts): void
    {
        // At least one minute, so an unset or zero value cannot close a run mid-call.
        $minutes = max(1, (int) config(
            'magic-starter.ai_runs.abandon_after_minutes',
            self::DEFAULT_ABANDON_AFTER_MINUTES,
        ));
        $abandoned = 0;

        AiRun::query()
            ->where('status', AiRunStatus::RUNNING->value)
            ->where('started_at', '<', $now->copy()->subMinutes($minutes))
            ->when($hasAttempts, static fn (Builder $query): Builder => $query->with('attempts'))
            ->chunkById(
                self::CHUNK_SIZE,
                static function (Collection $runs) use ($now, $hasAttempts, &$abandoned): void {
                    foreach ($runs as $run) {
                        $abandoned += AiRun::query()
                            ->whereKey($run->getKey())
                            ->where('status', AiRunStatus::RUNNING->value)
                            ->update([
                                ...AiRun::foldAttempts($hasAttempts ? $run->attempts : new Collection),
                                'status' => AiRunStatus::ABANDONED->value,
                                'finished_at' => $now,
                            ]);
                    }
                },
            );

        $this->components->info(sprintf(
            'Abandoned %d running %s that started over %d minutes ago.',
            $abandoned,
            Str::plural('AI run', $abandoned),
            $minutes,
        ));
    }
}
