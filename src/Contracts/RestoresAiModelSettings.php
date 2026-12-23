<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use AnilcanCakir\MagicStarter\Models\AiModelOverride;
use AnilcanCakir\MagicStarter\Models\AiModelSettingsVersion;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;

/**
 * Contract for bringing an earlier version of a task's settings back.
 */
interface RestoresAiModelSettings
{
    /**
     * Put the version's settings in force again, and record that as the task's next version.
     *
     * A version a reset wrote holds no settings; restoring it returns the task to its code defaults.
     *
     * @param  Authenticatable  $actor  The staff user restoring the version.
     *
     * @throws ValidationException When the task is no longer registered or no longer accepts the version's values.
     */
    public function restore(Authenticatable $actor, AiModelSettingsVersion $version): AiModelOverride;
}
