<?php

namespace AnilcanCakir\MagicStarter\Support\AiTasks;

use AnilcanCakir\MagicStarter\Enums\AiTaskSettingsSource;

/**
 * The limits and the schedule a task has right now, and where they came from.
 */
final readonly class ResolvedAiTaskSettings
{
    /**
     * @param  string|null  $schedule  A cron expression in the application's schedule timezone; null while the
     *                                 task does not run by itself.
     * @param  list<string>  $refused  The stored values that are not applied: limit fields and `schedule`.
     */
    public function __construct(
        public AiTaskLimits $limits,
        public ?string $schedule,
        public AiTaskSettingsSource $source,
        public array $refused = [],
    ) {}
}
