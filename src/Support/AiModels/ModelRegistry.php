<?php

namespace AnilcanCakir\MagicStarter\Support\AiModels;

use AnilcanCakir\MagicStarter\Enums\AiModelSettingsRefusal;
use InvalidArgumentException;

/**
 * Every AI task the host registered, keyed by the host's own task name.
 *
 * Bound as a singleton and filled once at boot. A registration mistake (a key
 * defined twice, a default outside its own allowed models) throws from
 * {@see self::define()}, so it fails the host's boot and its tests rather than
 * a call in production.
 */
final class ModelRegistry
{
    /**
     * The cap when the published config leaves `ai_models.max_tokens_cap` out.
     */
    public const DEFAULT_MAX_TOKENS_CAP = 32768;

    /** The width of the `key` columns; a longer key could never be stored. */
    private const MAX_KEY_LENGTH = 100;

    /** The width of the `model` and `fallback` columns. */
    private const MAX_MODEL_LENGTH = 128;

    /** @var array<string, ModelDefinition> */
    private array $definitions = [];

    /**
     * @param  list<string>  $allowed  The models staff may choose from, by the host's own names.
     *
     * @throws InvalidArgumentException When the key is too long or taken (letter case aside), an allowed model has
     *                                  no usable name, or the defaults are not settings staff could save.
     */
    public function define(string $key, string $label, array $allowed, ModelSettings $defaults): void
    {
        if (strlen($key) > self::MAX_KEY_LENGTH) {
            throw new InvalidArgumentException(
                "The AI task key [{$key}] is longer than " . self::MAX_KEY_LENGTH . ' characters.',
            );
        }

        // MySQL compares the `key` columns without case, so two such tasks would share one row.
        foreach (array_keys($this->definitions) as $taken) {
            if (mb_strtolower((string) $taken) === mb_strtolower($key)) {
                throw new InvalidArgumentException("The AI task [{$key}] is already defined as [{$taken}].");
            }
        }

        foreach ($allowed as $model) {
            if (trim($model) === '' || mb_strlen($model) > self::MAX_MODEL_LENGTH) {
                throw new InvalidArgumentException(
                    "The AI task [{$key}] allows the model [{$model}], whose name is blank or longer than "
                    . self::MAX_MODEL_LENGTH . ' characters.',
                );
            }
        }

        $definition = new ModelDefinition($key, $label, $allowed, $defaults);
        $refusals = $definition->refusals($defaults);

        if ($refusals !== []) {
            throw new InvalidArgumentException("The defaults of the AI task [{$key}] are refused: " . implode(
                ', ',
                array_map(static fn (AiModelSettingsRefusal $refusal): string => $refusal->value, $refusals),
            ) . '.');
        }

        $this->definitions[$key] = $definition;
    }

    /**
     * @throws InvalidArgumentException When no task is defined under the key.
     */
    public function get(string $key): ModelDefinition
    {
        return $this->find($key)
            ?? throw new InvalidArgumentException("No AI task is defined as [{$key}].");
    }

    /**
     * The task defined under the key, or null when the host registers none.
     */
    public function find(string $key): ?ModelDefinition
    {
        return $this->definitions[$key] ?? null;
    }

    /**
     * @return array<string, ModelDefinition> In definition order.
     */
    public function all(): array
    {
        return $this->definitions;
    }

    /**
     * The highest max tokens any task may be given, defaults and overrides alike.
     */
    public static function maxTokensCap(): int
    {
        return (int) config('magic-starter.ai_models.max_tokens_cap', self::DEFAULT_MAX_TOKENS_CAP);
    }
}
