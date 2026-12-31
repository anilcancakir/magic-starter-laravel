<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskSettingsChange;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;

/**
 * Return a registered AI task's limits and schedule to its code defaults.
 */
interface ResetsAiTaskSettings
{
    /**
     * @throws ValidationException When the task is unknown or changed since `$loadedVersion`.
     */
    public function reset(Authenticatable $actor, string $key, int $loadedVersion): AiTaskSettingsChange;
}
