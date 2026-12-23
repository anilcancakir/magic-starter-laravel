<?php

namespace AnilcanCakir\MagicStarter\Support\AiPrompts;

use AnilcanCakir\MagicStarter\Actions\SaveAiPromptOverride;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\ValidationException;

/**
 * The one check of a body staff wrote, shared by the save and the preview, so a body that could
 * not be saved is never tried on a model either.
 */
final class PromptOverrideInput
{
    /**
     * @param  array<string, mixed>  $input  The prompt `key`, the `body` and the `loaded_default_hash`.
     * @return PromptDefinition The registered prompt the body belongs to.
     *
     * @throws ValidationException Keyed on the field that was refused.
     */
    public static function validate(PromptRegistry $registry, array $input): PromptDefinition
    {
        // 1. A key nobody registered has no default to override.
        $key = (string) ($input['key'] ?? '');

        $definition = $registry->find($key);

        if ($definition === null) {
            throw self::refusal('key', 'unknown_key', ['key' => $key]);
        }

        $body = (string) ($input['body'] ?? '');

        // 2. A blank body would send the model an empty prompt.
        if (trim($body) === '') {
            throw self::refusal('body', 'blank_body');
        }

        // 3. A body past the limit is refused whole, never cut.
        if (mb_strlen($body) > SaveAiPromptOverride::MAX_BODY_LENGTH) {
            throw self::refusal('body', 'body_too_long', ['max' => (string) SaveAiPromptOverride::MAX_BODY_LENGTH]);
        }

        // 4. The editor opened on a code default that has since changed.
        if (($input['loaded_default_hash'] ?? null) !== $definition->defaultHash()) {
            throw self::refusal('body', 'default_changed');
        }

        // 5. The body must keep every phrase the host's parser or fence depends on.
        $missing = RequiredPhrases::missing($body, $definition->requiredPhrases);

        if ($missing !== []) {
            throw self::refusal('body', 'missing_phrases', [
                'phrases' => RequiredPhrases::describe($missing),
            ]);
        }

        return $definition;
    }

    /**
     * @param  string  $code  The message's key under `admin_ai.refusals`.
     * @param  array<string, string>  $replace
     */
    public static function refusal(string $field, string $code, array $replace = []): ValidationException
    {
        return ValidationException::withMessages([
            $field => Lang::get('magic-starter::admin_ai.refusals.' . $code, $replace),
        ]);
    }
}
