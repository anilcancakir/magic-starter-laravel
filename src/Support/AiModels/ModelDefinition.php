<?php

namespace AnilcanCakir\MagicStarter\Support\AiModels;

use AnilcanCakir\MagicStarter\Enums\AiModelSettingsRefusal;

/**
 * One AI task a host registered at boot: the models staff may choose from and
 * the settings the code calls it with.
 */
final readonly class ModelDefinition
{
    /** The highest temperature of a task that names none of its own. */
    public const DEFAULT_MAX_TEMPERATURE = 2.0;

    /**
     * @param  list<string>  $allowed  The host's own model names, for the model and the fallback alike.
     * @param  float|null  $maxTemperature  The highest temperature the task's models take; null when they take none.
     */
    public function __construct(
        public string $key,
        public string $label,
        public array $allowed,
        public ModelSettings $defaults,
        public ?float $maxTemperature = self::DEFAULT_MAX_TEMPERATURE,
    ) {}

    /**
     * Every reason this task does not accept the settings, empty when it does.
     *
     * The one check behind the registration, the save, the restore, the resolver
     * and the panel's status, so the five can never disagree.
     *
     * @return list<AiModelSettingsRefusal>
     */
    public function refusals(ModelSettings $settings): array
    {
        $refusals = [];

        if (! in_array($settings->model, $this->allowed, true)) {
            $refusals[] = AiModelSettingsRefusal::MODEL_NOT_ALLOWED;
        }

        if ($settings->fallback !== null && ! in_array($settings->fallback, $this->allowed, true)) {
            $refusals[] = AiModelSettingsRefusal::FALLBACK_NOT_ALLOWED;
        } elseif ($settings->fallback === $settings->model) {
            $refusals[] = AiModelSettingsRefusal::FALLBACK_IS_MODEL;
        }

        if ($settings->maxTokens < 1 || $settings->maxTokens > ModelRegistry::maxTokensCap()) {
            $refusals[] = AiModelSettingsRefusal::MAX_TOKENS_OUT_OF_RANGE;
        }

        if ($settings->temperature !== null && $this->maxTemperature === null) {
            $refusals[] = AiModelSettingsRefusal::TEMPERATURE_NOT_ACCEPTED;
        } elseif ($settings->temperature !== null
            && ! self::isTemperature($settings->temperature, $this->maxTemperature)) {
            $refusals[] = AiModelSettingsRefusal::TEMPERATURE_OUT_OF_RANGE;
        }

        return $refusals;
    }

    /**
     * Whether a value is a temperature from 0 to the given highest one that its column stores unchanged.
     *
     * The column keeps two decimals, so a third would be stored as another value with another hash.
     */
    public static function isTemperature(float $temperature, float $max): bool
    {
        return $temperature >= 0.0
            && $temperature <= $max
            && round($temperature, 2) === $temperature;
    }
}
