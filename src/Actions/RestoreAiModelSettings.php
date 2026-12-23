<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\RestoresAiModelSettings;
use AnilcanCakir\MagicStarter\Enums\AiModelSettingsChange;
use AnilcanCakir\MagicStarter\Models\AiModelOverride;
use AnilcanCakir\MagicStarter\Models\AiModelSettingsVersion;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelSettingsGuard;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelSettingsWriter;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Default model settings restore action.
 */
class RestoreAiModelSettings implements RestoresAiModelSettings
{
    public function __construct(
        private readonly ModelSettingsGuard $guard,
        private readonly ModelSettingsWriter $writer,
    ) {}

    public function restore(Authenticatable $actor, AiModelSettingsVersion $version): AiModelOverride
    {
        $settings = $version->settings();

        // The registration may have changed since the version was written, so its values are judged again.
        if ($settings !== null) {
            $this->guard->ensureAccepted($version->key, $settings);
        }

        return $this->writer->write(
            $actor,
            $version->key,
            $settings,
            AiModelSettingsChange::RESTORED,
            $version->version,
        );
    }
}
