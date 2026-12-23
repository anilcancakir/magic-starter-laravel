<?php

namespace AnilcanCakir\MagicStarter\Support\AiPrompts;

use AnilcanCakir\MagicStarter\Contracts\ResolvesPrompts;
use AnilcanCakir\MagicStarter\Enums\AiPromptOverrideStatus;
use AnilcanCakir\MagicStarter\Enums\AiPromptSource;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Models\AiPromptOverride;
use AnilcanCakir\MagicStarter\Support\RareWarning;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PDOException;
use SensitiveParameter;

/**
 * Answers a registered prompt's effective text: a body, then two newlines, then
 * the definition's boundary.
 *
 * The boundary is never stored or editable: it comes from the code registration
 * on every resolve, so no override can remove or alter it. An override replaces
 * the body only while its `default_hash` equals the CURRENT code default's hash
 * and it keeps every required phrase; staleness means the code default changed
 * after staff edited, and such an override is ignored until someone re-saves it.
 * One warning a day for each key says that its override is ignored, without the text.
 * With the ai-prompts feature off nothing is read and the code default answers.
 *
 * The overrides are read as one map through the shared cache under
 * {@see AiPromptOverride::CACHE_KEY}, which the model forgets on every save and
 * delete once the write has committed. There is deliberately no instance or
 * static memo on top: Octane and Horizon workers live for many requests, and a
 * memo would keep serving a deleted override until the worker restarts. The map
 * does expire after {@see self::CACHE_TTL_SECONDS}: a reader that rebuilt the map
 * from rows read before a commit can cache it just after the commit's forget, and
 * the expiry bounds how long that lost race can serve the old overrides.
 *
 * The read runs in its own transaction, a savepoint when the host already has one
 * open, so a failed read on PostgreSQL rolls back to the savepoint instead of
 * aborting the host's transaction.
 *
 * Failure mode: a database failure while reading (a missing table, a lost
 * connection, a database-backed cache store;
 * {@see \Illuminate\Database\QueryException} is a PDOException) answers the
 * code default and logs one warning an hour. A failure of any other cache
 * store, and anything that is not a database failure, propagates.
 */
final class PromptResolver implements ResolvesPrompts
{
    /** How long the cached map of overrides lives at most, however a write reaches the database. */
    public const CACHE_TTL_SECONDS = 300;

    /** How long an override that stays ignored is not warned about again. */
    public const IGNORED_WARNING_SECONDS = 86400;

    /** How long overrides that stay unreadable are not warned about again. */
    private const UNREADABLE_WARNING_SECONDS = 3600;

    /**
     * Whether this process already warned that the overrides could not be read. It stands in for the
     * shared cache, which may be on the database that failed.
     */
    private static bool $warnedUnreadable = false;

    public function __construct(
        private readonly PromptRegistry $registry,
    ) {}

    public function resolve(string $key): ResolvedPrompt
    {
        $definition = $this->registry->get($key);
        $body = $definition->body();
        $defaultHash = PromptDefinition::hashBody($body);
        $override = $this->currentOverride($definition, $defaultHash);

        return new ResolvedPrompt(
            text: ($override ?? $body) . "\n\n" . $definition->boundary(),
            source: $override === null ? AiPromptSource::CODE : AiPromptSource::OVERRIDE,
            defaultHash: $defaultHash,
        );
    }

    /**
     * The override body that applies to the definition, or null when the code default does.
     */
    private function currentOverride(PromptDefinition $definition, string $defaultHash): ?string
    {
        if (! Features::hasAiPromptFeatures()) {
            return null;
        }

        $override = $this->overrides($definition->key)[$definition->key] ?? null;

        if ($override === null) {
            return null;
        }

        if ($override['default_hash'] !== $defaultHash) {
            return self::ignored($definition->key, $override, AiPromptOverrideStatus::STALE);
        }

        if (RequiredPhrases::missing($override['body'], $definition->requiredPhrases) !== []) {
            return self::ignored($definition->key, $override, AiPromptOverrideStatus::INCOMPLETE);
        }

        return $override['body'];
    }

    /**
     * Say that the stored override does not apply. The marker holds the override and not the code default,
     * so a default that breaks the rule of being deterministic does not log a line per call.
     *
     * @param  array{body: string, default_hash: string}  $override
     */
    private static function ignored(
        string $key,
        #[SensitiveParameter] array $override,
        AiPromptOverrideStatus $status,
    ): null {
        RareWarning::log(
            implode(':', [
                'ai-prompt-override-ignored',
                $key,
                $status->value,
                $override['default_hash'],
                PromptDefinition::hashBody($override['body']),
            ]),
            self::IGNORED_WARNING_SECONDS,
            'A stored AI prompt override does not apply; the code default answers until staff save it again.',
            [
                'reason' => 'ai_prompt_override_ignored',
                'key' => $key,
                'status' => $status->value,
            ],
        );

        return null;
    }

    /**
     * Every stored override keyed by prompt key, or none when the database cannot answer.
     *
     * @return array<string, array{body: string, default_hash: string}>
     */
    private function overrides(string $key): array
    {
        try {
            return Cache::remember(
                AiPromptOverride::CACHE_KEY,
                self::CACHE_TTL_SECONDS,
                static fn (): array => DB::transaction(static fn (): array => AiPromptOverride::query()
                    ->get([
                        'key',
                        'body',
                        'default_hash',
                    ])
                    ->mapWithKeys(static fn (AiPromptOverride $override): array => [
                        $override->key => [
                            'body' => $override->body,
                            'default_hash' => $override->default_hash,
                        ],
                    ])
                    ->all()),
            );
        } catch (PDOException $exception) {
            if (! self::$warnedUnreadable) {
                self::$warnedUnreadable = true;

                RareWarning::log(
                    'ai-prompt-overrides-unreadable',
                    self::UNREADABLE_WARNING_SECONDS,
                    'The AI prompt overrides could not be read; the code default answers.',
                    [
                        'reason' => 'ai_prompt_overrides_unreadable',
                        'key' => $key,
                        // A database-backed cache store binds the bodies, which the whole message repeats.
                        'exception' => PromptOverrideWriteFailed::reason($exception),
                    ],
                    evenUncounted: true,
                );
            }

            return [];
        }
    }
}
