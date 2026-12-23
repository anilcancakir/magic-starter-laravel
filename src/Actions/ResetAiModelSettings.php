<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\ResetsAiModelSettings;
use AnilcanCakir\MagicStarter\Enums\AiModelSettingsChange;
use AnilcanCakir\MagicStarter\Models\AiModelOverride;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelSettingsWriter;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Default model settings reset action.
 */
class ResetAiModelSettings implements ResetsAiModelSettings
{
    public function __construct(
        private readonly ModelSettingsWriter $writer,
    ) {}

    public function reset(Authenticatable $actor, AiModelOverride $override): AiModelOverride
    {
        return $this->writer->write($actor, $override->key, null, AiModelSettingsChange::RESET);
    }
}
