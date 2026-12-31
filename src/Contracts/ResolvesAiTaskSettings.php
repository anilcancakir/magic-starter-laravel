<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use AnilcanCakir\MagicStarter\Support\AiTasks\ResolvedAiTaskSettings;
use InvalidArgumentException;

/**
 * What a host asks before it works on a registered AI task. The package enforces no limit: read them before
 * a call, as with the model settings.
 */
interface ResolvesAiTaskSettings
{
    /**
     * @throws InvalidArgumentException When no task is defined under the key.
     */
    public function resolve(string $key): ResolvedAiTaskSettings;

    /**
     * What the task's runs, and those it covers, cost since midnight UTC, as a decimal string of US dollars;
     * null without the AI run log.
     *
     * @throws InvalidArgumentException When no task is defined under the key.
     */
    public function spentToday(string $key): ?string;
}
