<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\SavesAiModelSettings;
use AnilcanCakir\MagicStarter\Enums\AiModelSettingsChange;
use AnilcanCakir\MagicStarter\Models\AiModelOverride;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelSettings;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelSettingsGuard;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelSettingsWriter;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Validator;

/**
 * Default model settings save action.
 */
class SaveAiModelSettings implements SavesAiModelSettings
{
    public function __construct(
        private readonly ModelSettingsGuard $guard,
        private readonly ModelSettingsWriter $writer,
    ) {}

    public function save(Authenticatable $actor, array $input): AiModelOverride
    {
        // 1. The shape of the input; which values the task accepts is its registration's to say.
        $data = Validator::make($input, [
            'key' => ['required', 'string'],
            'model' => ['required', 'string'],
            'fallback' => ['nullable', 'string'],
            'max_tokens' => ['required', 'integer'],
            'temperature' => ['nullable', 'numeric'],
            'loaded_version' => ['sometimes', 'integer', 'min:0'],
        ], attributes: (array) __('magic-starter::admin_ai.models.fields'))->validate();

        $settings = new ModelSettings(
            model: $data['model'],
            fallback: filled($data['fallback'] ?? null) ? $data['fallback'] : null,
            maxTokens: (int) $data['max_tokens'],
            temperature: filled($data['temperature'] ?? null) ? (float) $data['temperature'] : null,
        );

        // 2. The task has to exist and accept every value.
        $this->guard->ensureAccepted($data['key'], $settings);

        // 3. The setting and its version are one write, refused when the task changed since it was loaded.
        return $this->writer->write(
            $actor,
            $data['key'],
            $settings,
            AiModelSettingsChange::SAVED,
            loadedVersion: isset($data['loaded_version']) ? (int) $data['loaded_version'] : null,
        );
    }
}
