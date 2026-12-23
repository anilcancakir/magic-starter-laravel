<?php

namespace AnilcanCakir\MagicStarter\Support\AiModels;

/**
 * What one AI task is called with: a model, the model tried when it fails, and
 * the two limits of the answer.
 *
 * The names are the host's own; the package never calls a model. Nothing is
 * checked here: {@see ModelDefinition::refusals()} says whether a task accepts
 * the values.
 */
final readonly class ModelSettings
{
    /**
     * @param  string|null  $fallback  Null when the host has nothing else to try.
     * @param  float|null  $temperature  From 0 to the task's highest with at most two decimals; null leaves the
     *                                   provider's own.
     */
    public function __construct(
        public string $model,
        public ?string $fallback,
        public int $maxTokens,
        public ?float $temperature = null,
    ) {}

    /**
     * The sha256 of the four values, so equal settings hash alike wherever they come from.
     */
    public function hash(): string
    {
        return hash('sha256', json_encode([
            'model' => $this->model,
            'fallback' => $this->fallback,
            'max_tokens' => $this->maxTokens,
            // Written with its two decimals, so 1, 1.0 and a decimal column's "1.00" are one value.
            'temperature' => $this->temperature === null ? null : number_format($this->temperature, 2, '.', ''),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The values under the names the override and version tables store them by.
     *
     * @return array{model: string, fallback: string|null, max_tokens: int, temperature: float|null}
     */
    public function toColumns(): array
    {
        return [
            'model' => $this->model,
            'fallback' => $this->fallback,
            'max_tokens' => $this->maxTokens,
            'temperature' => $this->temperature,
        ];
    }
}
