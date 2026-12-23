<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\SavesAiPromptOverrides;
use AnilcanCakir\MagicStarter\Models\AiPromptOverride;
use AnilcanCakir\MagicStarter\Models\AiPromptOverrideVersion;
use AnilcanCakir\MagicStarter\Support\AiPrompts\PromptOverrideInput;
use AnilcanCakir\MagicStarter\Support\AiPrompts\PromptOverrideWriteFailed;
use AnilcanCakir\MagicStarter\Support\AiPrompts\PromptRegistry;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PDOException;
use RuntimeException;
use SensitiveParameter;

/**
 * Default prompt override save action.
 *
 * Every refusal is a `ValidationException` keyed on the field. The stored
 * `default_hash` is the registry's current hash, never the client's value: the
 * client's `loaded_default_hash` only proves the editor opened on the code
 * default that is live now, and an edit started on an older one is refused even
 * when its body is valid, so a changed default is reviewed instead of silently
 * overwritten.
 *
 * A body longer than {@see MAX_BODY_LENGTH} characters is refused: a prompt is sent with every call,
 * so an unbounded one is an unbounded bill.
 *
 * The save and its {@see AiPromptOverrideVersion} commit together or not at all. An application
 * that upgraded without the versions migration saves without a version.
 *
 * With a `loaded_version` the save is refused when another version is the newest one by now, so a
 * stale form never undoes another person's save. A caller that showed no body first leaves it out.
 */
class SaveAiPromptOverride implements SavesAiPromptOverrides
{
    /**
     * The longest body a save accepts, in characters.
     */
    public const MAX_BODY_LENGTH = 32000;

    /**
     * Two first saves of one key can deadlock on MySQL's gap locks; the loser runs again.
     */
    private const ATTEMPTS = 3;

    public function __construct(
        private readonly PromptRegistry $registry,
    ) {}

    /**
     * Validate and save the override of one prompt, creating its row or replacing its body.
     *
     * @param  Authenticatable  $actor  The staff user saving the override.
     * @param  array<string, mixed>  $input  The prompt `key`, the new `body`, the `loaded_default_hash` and
     *                                       optionally the `loaded_version`.
     * @return AiPromptOverride The saved override.
     *
     * @throws ValidationException
     * @throws PromptOverrideWriteFailed When the database refused, without the body its own message holds.
     * @throws RuntimeException When a model listener cancelled the write; nothing of it is kept.
     */
    public function save(Authenticatable $actor, #[SensitiveParameter] array $input): AiPromptOverride
    {
        // 1. Refuse what the resolver could not apply.
        $definition = PromptOverrideInput::validate($this->registry, $input);

        $content = [
            'body' => (string) $input['body'],
            'default_hash' => $definition->defaultHash(),
        ];

        $keepsVersions = AiPromptOverrideVersion::tableExists();

        $write = function () use ($actor, $input, $definition, $content, $keepsVersions): AiPromptOverride {
            // 2. One row per key, locked until the commit. Of two first saves the second waits for the
            //    first and then reads its row, so it is held to the steps below like any later save.
            $override = AiPromptOverride::query()
                ->lockForUpdate()
                ->firstOrCreate(['key' => $definition->key], $content);

            if (! $override->exists) {
                throw self::cancelled($definition->key);
            }

            if ($keepsVersions) {
                $this->refuseStale($override, $input);
            }

            if (! $override->wasRecentlyCreated) {
                // 3. Keep the replaced body when no version holds it, before it is gone.
                if ($keepsVersions) {
                    $override->keepUnversionedBody();
                }

                if (! $override->fill($content)->save()) {
                    throw self::cancelled($definition->key);
                }
            }

            // 4. The version of this save, under its author.
            if ($keepsVersions) {
                $override->recordVersion([
                    ...$content,
                    'saved_by' => $actor->getAuthIdentifier(),
                ]);
            }

            return $override;
        };

        try {
            return DB::transaction($write, self::ATTEMPTS);
        } catch (PDOException $exception) {
            throw new PromptOverrideWriteFailed($exception);
        }
    }

    private static function cancelled(string $key): RuntimeException
    {
        return new RuntimeException("A listener cancelled the save of the prompt override [{$key}].");
    }

    /**
     * Refuse an editor that opened on another version than the newest, or on none when there is one now.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    private function refuseStale(AiPromptOverride $override, array $input): void
    {
        if (! array_key_exists('loaded_version', $input)) {
            return;
        }

        $loaded = $input['loaded_version'];
        $newest = $override->newestVersionLocked()?->getKey();

        // Compared as text: a form field hands an integer id back as a string.
        if ($loaded === $newest || (is_scalar($loaded) && (string) $loaded === (string) $newest)) {
            return;
        }

        throw PromptOverrideInput::refusal('loaded_version', 'changed_since_loaded');
    }
}
