<?php

namespace AnilcanCakir\MagicStarter\Support\AiTasks;

use AnilcanCakir\MagicStarter\Enums\AiTaskTrigger;

/**
 * What a task's `run` closure is told about one start.
 *
 * Pass {@see self::$startedBy} to every {@see \AnilcanCakir\MagicStarter\Support\AiRuns\AiRunStart} the work
 * opens, so the run log can say who started it.
 */
final readonly class AiTaskStart
{
    /**
     * @param  int|string|null  $startedBy  The staff member's key; null for a start by the schedule.
     */
    public function __construct(
        public string $key,
        public AiTaskTrigger $trigger,
        public int|string|null $startedBy = null,
    ) {}
}
