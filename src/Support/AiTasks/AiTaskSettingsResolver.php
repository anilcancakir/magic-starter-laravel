<?php

namespace AnilcanCakir\MagicStarter\Support\AiTasks;

use AnilcanCakir\MagicStarter\Contracts\ChecksAiTaskDayLimits;
use AnilcanCakir\MagicStarter\Contracts\ResolvesAiTaskSettings;
use AnilcanCakir\MagicStarter\Enums\AiTaskSettingsSource;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Models\AiRun;
use AnilcanCakir\MagicStarter\Models\AiTaskOverride;
use AnilcanCakir\MagicStarter\Support\RareWarning;
use Cron\CronExpression;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;

/**
 * Answers a task's limits and schedule: each stored value of staff while the registration accepts it, the
 * code default otherwise.
 *
 * Unlike the model settings, the values are judged one by one: a refused limit must never bring a code
 * schedule back that staff turned off, because that would restart work they stopped. A stored schedule that
 * does not parse answers none for the same reason. With the ai-tasks feature off nothing is read.
 *
 * The overrides are read like the model overrides: one map in the shared cache under
 * {@see AiTaskOverride::CACHE_KEY}, forgotten once a write has committed. A database failure answers the code
 * defaults with one warning per process. The scheduler does not use this map, it reads the rows itself, so it
 * can tell a missing table from a database that cannot answer.
 */
final class AiTaskSettingsResolver implements ChecksAiTaskDayLimits, ResolvesAiTaskSettings
{
    /** How long the cached map of overrides lives at most, however a write reaches the database. */
    public const CACHE_TTL_SECONDS = 300;

    /** How long a value that stays ignored is not warned about again. */
    public const IGNORED_WARNING_SECONDS = 86400;

    private static bool $warnedUnreadable = false;

    public function __construct(
        private readonly AiTaskRegistry $registry,
        private readonly AiTaskRunLog $runs,
    ) {}

    public function resolve(string $key): ResolvedAiTaskSettings
    {
        $task = $this->registry->get($key);

        return $this->apply($task, Features::hasAiTaskFeatures() ? ($this->overrides()[$key] ?? []) : []);
    }

    public function spentToday(string $key): ?string
    {
        return $this->runs->spentToday($this->registry->get($key)->runKeys());
    }

    public function isPastDayLimit(string $key): bool
    {
        $limit = $this->resolve($key)->limits->maxDayCostUsd;

        if ($limit === null) {
            return false;
        }

        $spent = $this->spentToday($key);

        return $spent !== null && AiRun::usdUnits($spent) >= AiRun::usdUnits($limit);
    }

    /**
     * The task's settings with these stored values over its code defaults.
     *
     * @param  array<string, mixed>  $stored  Keyed by {@see AiTaskOverride::SETTINGS}; a null or absent value is
     *                                        one staff left alone.
     */
    public function apply(AiTaskDefinition $task, array $stored): ResolvedAiTaskSettings
    {
        $limits = [];
        $refused = [];
        $applied = false;

        foreach (AiTaskLimits::FIELDS as $field) {
            $value = $stored[$field] ?? null;
            $limits[$field] = $task->limits->get($field);

            if ($value === null) {
                continue;
            }

            $cap = $task->caps->get($field);

            if ($cap === null || ! AiTaskLimits::isValid($field, $value) || AiTaskLimits::exceeds($field, $value, $cap)) {
                $refused[] = $field;

                continue;
            }

            $limits[$field] = $value;
            $applied = true;
        }

        $schedule = $task->schedule;
        // One stored before the task stopped taking a schedule is not staff's mistake, so it is not refused.
        $value = $task->schedulable ? ($stored['schedule'] ?? null) : null;

        if ($value !== null) {
            $schedule = null;

            if ($value === AiTaskSchedule::OFF) {
                $applied = true;
            } elseif (CronExpression::isValidExpression((string) $value)) {
                $schedule = (string) $value;
                $applied = true;
            } else {
                $refused[] = 'schedule';
            }
        }

        if ($refused !== []) {
            RareWarning::log(
                'ai-task-override-ignored:' . $task->key . ':' . implode(',', $refused),
                self::IGNORED_WARNING_SECONDS,
                'A stored AI task override is not accepted by its task and is not applied.',
                [
                    'reason' => 'ai_task_override_ignored',
                    'key' => $task->key,
                    'fields' => $refused,
                ],
            );
        }

        return new ResolvedAiTaskSettings(
            limits: AiTaskLimits::fromArray($limits),
            schedule: $schedule,
            source: $applied ? AiTaskSettingsSource::OVERRIDE : AiTaskSettingsSource::CODE,
            refused: $refused,
        );
    }

    /**
     * Every stored override keyed by task, or none when the database cannot answer.
     *
     * @return array<string, array<string, mixed>>
     */
    private function overrides(): array
    {
        try {
            return Cache::remember(
                AiTaskOverride::CACHE_KEY,
                self::CACHE_TTL_SECONDS,
                static fn (): array => DB::transaction(static fn (): array => AiTaskOverride::query()
                    ->get()
                    ->mapWithKeys(static fn (AiTaskOverride $row): array => [$row->key => $row->settings()])
                    ->all()),
            );
        } catch (PDOException $exception) {
            if (! self::$warnedUnreadable) {
                self::$warnedUnreadable = true;

                Log::warning('The AI task overrides could not be read; the code defaults answer.', [
                    'reason' => 'ai_task_overrides_unreadable',
                    'exception' => $exception->getMessage(),
                ]);
            }

            return [];
        }
    }
}
