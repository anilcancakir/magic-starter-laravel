<?php

namespace AnilcanCakir\MagicStarter\Support\AiModels;

use AnilcanCakir\MagicStarter\Contracts\ResolvesModelSettings;
use AnilcanCakir\MagicStarter\Enums\AiModelSettingsRefusal;
use AnilcanCakir\MagicStarter\Enums\AiModelSettingsSource;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Models\AiModelOverride;
use AnilcanCakir\MagicStarter\Support\RareWarning;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;

/**
 * Answers the settings a registered task is called with: the staff override
 * while the registration accepts every value of it, the code defaults otherwise.
 *
 * An override is never mixed with the defaults. One value the task no longer
 * accepts, a model that left `allowed`, a limit above a lowered cap or a
 * temperature above the task's highest, brings all four defaults back, and one
 * warning a day says so. With the ai-models feature off nothing is read.
 *
 * The overrides are read like the prompt overrides
 * ({@see \AnilcanCakir\MagicStarter\Support\AiPrompts\PromptResolver}): one map
 * in the shared cache under {@see AiModelOverride::CACHE_KEY}, forgotten once a
 * write has committed, with an expiry that bounds a lost race, no memo in the
 * process because Octane and Horizon workers would keep serving it, and the
 * read in a savepoint of its own so a failure leaves the host's PostgreSQL
 * transaction usable.
 *
 * Failure mode: a database failure while reading (a missing table, a lost
 * connection, a database-backed cache store) answers the code defaults and logs
 * one warning per process. Any other failure propagates.
 */
final class ModelSettingsResolver implements ResolvesModelSettings
{
    /** How long the cached map of overrides lives at most, however a write reaches the database. */
    public const CACHE_TTL_SECONDS = 300;

    /** How long an override that stays ignored is not warned about again. */
    public const IGNORED_WARNING_SECONDS = 86400;

    /** Whether this process already warned that the overrides could not be read. */
    private static bool $warnedUnreadable = false;

    public function __construct(
        private readonly ModelRegistry $registry,
    ) {}

    public function resolve(string $key): ResolvedModelSettings
    {
        $definition = $this->registry->get($key);
        $override = $this->appliedOverride($definition);

        return new ResolvedModelSettings(
            settings: $override ?? $definition->defaults,
            source: $override === null ? AiModelSettingsSource::CODE : AiModelSettingsSource::OVERRIDE,
        );
    }

    private function appliedOverride(ModelDefinition $definition): ?ModelSettings
    {
        if (! Features::hasAiModelFeatures()) {
            return null;
        }

        $columns = $this->overrides($definition->key)[$definition->key] ?? null;

        if ($columns === null) {
            return null;
        }

        $settings = new ModelSettings(
            model: $columns['model'],
            fallback: $columns['fallback'],
            maxTokens: $columns['max_tokens'],
            temperature: $columns['temperature'],
        );

        $refusals = $definition->refusals($settings);

        if ($refusals === []) {
            return $settings;
        }

        RareWarning::log(
            "ai-model-override-ignored:{$definition->key}:{$settings->hash()}",
            self::IGNORED_WARNING_SECONDS,
            'A stored AI model override is not accepted by its task; the code defaults answer.',
            [
                'reason' => 'ai_model_override_ignored',
                'key' => $definition->key,
                'refusals' => array_map(
                    static fn (AiModelSettingsRefusal $refusal): string => $refusal->value,
                    $refusals,
                ),
            ],
        );

        return null;
    }

    /**
     * Every stored override keyed by task, without the tasks that were reset, or none when the database
     * cannot answer.
     *
     * @return array<string, array{model: string, fallback: string|null, max_tokens: int, temperature: float|null}>
     */
    private function overrides(string $key): array
    {
        try {
            return Cache::remember(
                AiModelOverride::CACHE_KEY,
                self::CACHE_TTL_SECONDS,
                static fn (): array => DB::transaction(static fn (): array => AiModelOverride::query()
                    ->whereNotNull('model')
                    ->get()
                    ->mapWithKeys(static fn (AiModelOverride $override): array => [
                        $override->key => $override->settings()?->toColumns(),
                    ])
                    ->all()),
            );
        } catch (PDOException $exception) {
            if (! self::$warnedUnreadable) {
                self::$warnedUnreadable = true;

                Log::warning('The AI model overrides could not be read; the code defaults answer.', [
                    'reason' => 'ai_model_overrides_unreadable',
                    'key' => $key,
                    'exception' => $exception->getMessage(),
                ]);
            }

            return [];
        }
    }
}
