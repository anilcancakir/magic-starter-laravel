<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;

/**
 * Start a registered AI task by hand, for a staff member.
 */
interface StartsAiTasks
{
    /**
     * @throws ValidationException On `key`, when the task may not start now.
     */
    public function start(Authenticatable $actor, string $key): void;
}
