<?php

namespace AnilcanCakir\MagicStarter\Support\AiTasks;

use AnilcanCakir\MagicStarter\Models\AiTaskOverride;

/**
 * One write of a task's override: the row and its values before and after, which the audit trail records.
 */
final readonly class AiTaskSettingsChange
{
    /**
     * @param  array<string, int|string|null>  $old
     * @param  array<string, int|string|null>  $new
     */
    public function __construct(
        public AiTaskOverride $override,
        public array $old,
        public array $new,
    ) {}
}
