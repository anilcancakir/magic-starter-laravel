<?php

namespace AnilcanCakir\MagicStarter\Support\AiModels;

use AnilcanCakir\MagicStarter\Enums\AiModelSettingsRefusal;

/**
 * One AI task a host registered at boot: the models staff may choose from and
 * the settings the code calls it with.
 */
final readonly class ModelDefinition
{
    private const MAX_TEMPERATURE = 2.0;

    /**
     * @param  list<string>  $allowed  The host's own model names, for the model and the fallback alike.
     */
    public function __construct(
        public string $key,
        public string $label,
        public array $allowed,
        public ModelSettings $defaults,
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

        if ($settings->temperature !== null && ! $this->acceptsTemperature($settings->temperature)) {
            $refusals[] = AiModelSettingsRefusal::TEMPERATURE_OUT_OF_RANGE;
        }

        return $refusals;
    }

    /**
     * The column keeps two decimals, so a third would be stored as another value with another hash.
     */
    private function acceptsTemperature(float $temperature): bool
    {
        return $temperature >= 0.0
            && $temperature <= self::MAX_TEMPERATURE
            && round($temperature, 2) === $temperature;
    }
}
