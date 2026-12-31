<?php

namespace AnilcanCakir\MagicStarter\Console;

use AnilcanCakir\MagicStarter\Enums\AiTaskRefusal;
use AnilcanCakir\MagicStarter\Enums\AiTaskTrigger;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Models\AiTaskOverride;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskDefinition;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskRegistry;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskSchedule;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskSettingsResolver;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskStarter;
use AnilcanCakir\MagicStarter\Support\MigrationHelper;
use AnilcanCakir\MagicStarter\Support\RareWarning;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDOException;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Start every AI task that is due, run by the package's scheduler entry every minute.
 *
 * - It looks back `ai_tasks.lookback_minutes`, because the scheduler runs its events one after another and can
 *   miss a minute, and ignores due minutes from before the schedule was last saved.
 * - A task and its due minute are claimed with an atomic cache add, then with the `last_due_at` of the task's
 *   row, which survives a cleared cache. A claimed minute is never tried again, so a start is at most once.
 * - The rows are read here and not through the resolver's cache, so a saved schedule applies from the next
 *   minute. Only a missing table answers the code defaults: a database that cannot be read starts nothing.
 */
#[AsCommand(name: self::NAME)]
class RunDueAiTasksCommand extends Command
{
    public const NAME = 'magic-starter:ai-tasks:run-due';

    public const DEFAULT_LOOKBACK_MINUTES = 10;

    protected $signature = self::NAME;

    protected $description = 'Start the AI tasks that are due';

    public function handle(AiTaskRegistry $registry, AiTaskSettingsResolver $resolver, AiTaskStarter $starter): int
    {
        if (! Features::hasAiTaskFeatures()) {
            return self::SUCCESS;
        }

        $tasks = array_filter($registry->all(), static fn (AiTaskDefinition $task): bool => $task->run !== null);

        if ($tasks === []) {
            return self::SUCCESS;
        }

        $hasTable = true;

        try {
            $rows = AiTaskOverride::query()->get()->keyBy('key');
        } catch (PDOException $exception) {
            if (Schema::hasTable('ai_task_overrides')) {
                report($exception);

                return self::FAILURE;
            }

            RareWarning::log(
                'ai-task-overrides-table-missing',
                86400,
                'The ai_task_overrides table is missing; the AI tasks run on their code schedules.',
                ['reason' => 'ai_task_overrides_table_missing'],
                evenUncounted: true,
            );

            $hasTable = false;
            $rows = collect();
        }

        foreach ($tasks as $task) {
            try {
                $this->tick($task, $rows->get($task->key), $hasTable, $resolver, $starter, $registry);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return self::SUCCESS;
    }

    private function tick(
        AiTaskDefinition $task,
        ?AiTaskOverride $row,
        bool $hasTable,
        AiTaskSettingsResolver $resolver,
        AiTaskStarter $starter,
        AiTaskRegistry $registry,
    ): void {
        $schedule = $resolver->apply($task, $row?->settings() ?? [])->schedule;

        if ($schedule === null) {
            return;
        }

        $lookback = max(1, (int) config('magic-starter.ai_tasks.lookback_minutes', self::DEFAULT_LOOKBACK_MINUTES));
        $due = AiTaskSchedule::latestDue($schedule, $lookback);

        if ($due === null) {
            return;
        }

        if ($row !== null && ($due < (int) $row->schedule_saved_at || $due <= (int) $row->last_due_at)) {
            return;
        }

        // Held past the lookback, after which the minute is not looked at again.
        if (! Cache::add("magic-starter:ai-task-due:{$task->key}:{$due}", true, ($lookback + 5) * 60)) {
            return;
        }

        $refusal = $starter->refusal($task);

        if ($refusal === AiTaskRefusal::FAULTY) {
            report(new InvalidArgumentException(
                "The AI task [{$task->key}] names what nobody registered: "
                . implode(', ', $registry->faults($task)) . '.',
            ));
        }

        if ($refusal !== null || ($hasTable && ! $this->claimRow($task->key, $due))) {
            return;
        }

        $starter->start($task, AiTaskTrigger::SCHEDULE);
    }

    /**
     * Write the due minute on the task's row, unless a later or equal one is there or staff saved the schedule
     * since. Through the query builder: a start is not a change of staff, so it fires no model event.
     */
    private function claimRow(string $key, int $due): bool
    {
        $now = now();

        AiTaskOverride::query()->toBase()->insertOrIgnore([
            ...(MigrationHelper::usesUuids() ? ['id' => (string) Str::orderedUuid()] : []),
            'key' => $key,
            'version' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return AiTaskOverride::query()
            ->toBase()
            ->where('key', $key)
            ->where(static fn ($query) => $query->whereNull('last_due_at')->orWhere('last_due_at', '<', $due))
            ->where(static fn ($query) => $query->whereNull('schedule_saved_at')
                ->orWhere('schedule_saved_at', '<=', $due))
            ->update(['last_due_at' => $due]) === 1;
    }
}
