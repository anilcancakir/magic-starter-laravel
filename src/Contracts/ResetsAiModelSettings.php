<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use AnilcanCakir\MagicStarter\Models\AiModelOverride;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Contract for returning a task to its code defaults.
 */
interface ResetsAiModelSettings
{
    /**
     * Clear the task's settings, and record that as its next version. The row stays, with its history.
     *
     * @param  Authenticatable  $actor  The staff user resetting the task.
     */
    public function reset(Authenticatable $actor, AiModelOverride $override): AiModelOverride;
}
