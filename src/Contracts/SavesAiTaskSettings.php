<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskSettingsChange;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;

/**
 * Save the limits and the schedule staff chose for a registered AI task.
 */
interface SavesAiTaskSettings
{
    /**
     * @param  array<string, mixed>  $input  `key`, `loaded_version`, and any of `max_steps`, `max_tokens`,
     *                                       `max_run_cost_usd`, `max_day_cost_usd` and `schedule`. A field that is
     *                                       absent keeps what is stored; a null or empty one returns to the code
     *                                       default. `schedule` is `off` or one of the panel's choices.
     *
     * @throws ValidationException When a value is refused or the task changed since `loaded_version`.
     */
    public function save(Authenticatable $actor, array $input): AiTaskSettingsChange;
}
