<?php

namespace AnilcanCakir\MagicStarter\Support\AiModels;

use AnilcanCakir\MagicStarter\Enums\AiModelSettingsSource;

/**
 * The settings a host makes one model call with, where they came from, and the
 * hash an AI run records.
 */
final readonly class ResolvedModelSettings
{
    public string $model;

    public ?string $fallback;

    public int $maxTokens;

    public ?float $temperature;

    /** {@see ModelSettings::hash()}, computed here so it cannot disagree with the values. */
    public string $hash;

    public function __construct(ModelSettings $settings, public AiModelSettingsSource $source)
    {
        $this->model = $settings->model;
        $this->fallback = $settings->fallback;
        $this->maxTokens = $settings->maxTokens;
        $this->temperature = $settings->temperature;
        $this->hash = $settings->hash();
    }
}
