<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\SavesAiPromptOverrides;
use AnilcanCakir\MagicStarter\Models\AiPromptOverride;
use AnilcanCakir\MagicStarter\Models\AiPromptOverrideVersion;
use AnilcanCakir\MagicStarter\Support\AiPrompts\PromptOverrideInput;
use AnilcanCakir\MagicStarter\Support\AiPrompts\PromptRegistry;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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
 */
class SaveAiPromptOverride implements SavesAiPromptOverrides
{
    /**
     * The longest body a save accepts, in characters.
     */
    public const MAX_BODY_LENGTH = 32000;

    public function __construct(
        private readonly PromptRegistry $registry,
    ) {}

    /**
     * Validate and save the override of one prompt, creating its row or replacing its body.
     *
     * @param  Authenticatable  $actor  The staff user saving the override.
     * @param  array<string, mixed>  $input  The prompt `key`, the new `body` and the `loaded_default_hash`.
     * @return AiPromptOverride The saved override.
     *
     * @throws ValidationException
     */
    public function save(Authenticatable $actor, array $input): AiPromptOverride
    {
        // 1. Refuse what the resolver could not apply.
        $definition = PromptOverrideInput::validate($this->registry, $input);

        $content = [
            'body' => (string) $input['body'],
            'default_hash' => $definition->defaultHash(),
        ];

        $keepsVersions = AiPromptOverrideVersion::tableExists();

        return DB::transaction(function () use ($actor, $definition, $content, $keepsVersions): AiPromptOverride {
            // 2. Keep the replaced body when no version holds it, before it is gone.
            if ($keepsVersions) {
                $this->keepUnversionedBody($definition->key);
            }

            // 3. One row per key, with the hash computed here and never taken from the client.
            $override = AiPromptOverride::query()->updateOrCreate(['key' => $definition->key], $content);

            // 4. The version of this save, under its author.
            if ($keepsVersions) {
                AiPromptOverrideVersion::query()->create([
                    ...$content,
                    'key' => $definition->key,
                    'saved_by' => $actor->getAuthIdentifier(),
                ]);
            }

            return $override;
        });
    }

    /**
     * Record the stored body as a version with an unknown author, dated when it was saved, unless the
     * newest version already is that body. It is missing for an override saved before versions were kept.
     *
     * The row stays locked until the save commits, so two saves at once cannot both record it.
     */
    private function keepUnversionedBody(string $key): void
    {
        $stored = AiPromptOverride::query()->where('key', $key)->lockForUpdate()->first();

        if ($stored === null) {
            return;
        }

        $newest = $stored->versions()->first();

        if ($newest?->body === $stored->body && $newest->default_hash === $stored->default_hash) {
            return;
        }

        AiPromptOverrideVersion::query()->create([
            'key' => $key,
            'body' => $stored->body,
            'default_hash' => $stored->default_hash,
            'created_at' => $stored->updated_at,
        ]);
    }
}
