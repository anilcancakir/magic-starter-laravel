<?php

namespace AnilcanCakir\MagicStarter\Enums;

use AnilcanCakir\MagicStarter\Support\AiModels\ModelDefinition;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelRegistry;

/**
 * Why a registered AI task does not accept model settings.
 *
 * Never stored. The values are the translation keys of the messages and the
 * reasons a refused registration names.
 */
enum AiModelSettingsRefusal: string
{
    case MODEL_NOT_ALLOWED = 'model_not_allowed';
    case FALLBACK_NOT_ALLOWED = 'fallback_not_allowed';
    case FALLBACK_IS_MODEL = 'fallback_is_model';
    case MAX_TOKENS_OUT_OF_RANGE = 'max_tokens_out_of_range';
    case TEMPERATURE_OUT_OF_RANGE = 'temperature_out_of_range';
    case TEMPERATURE_NOT_ACCEPTED = 'temperature_not_accepted';

    /**
     * The input a save reports it on.
     */
    public function field(): string
    {
        return match ($this) {
            self::MODEL_NOT_ALLOWED => 'model',
            self::FALLBACK_NOT_ALLOWED, self::FALLBACK_IS_MODEL => 'fallback',
            self::MAX_TOKENS_OUT_OF_RANGE => 'max_tokens',
            self::TEMPERATURE_OUT_OF_RANGE, self::TEMPERATURE_NOT_ACCEPTED => 'temperature',
        };
    }

    /**
     * The reason in the staff user's language.
     *
     * @param  ModelDefinition|null  $definition  The task that refused, whose highest temperature the message names;
     *                                            without it the package's default is named.
     */
    public function message(?ModelDefinition $definition = null): string
    {
        $max = $this === self::TEMPERATURE_OUT_OF_RANGE
            ? $definition->maxTemperature ?? ModelDefinition::DEFAULT_MAX_TEMPERATURE
            : ModelRegistry::maxTokensCap();

        return (string) __("magic-starter::admin_ai.models.refusals.{$this->value}", [
            'max' => (string) $max,
        ]);
    }
}
