<?php

namespace AnilcanCakir\MagicStarter\Support\AiModels;

use Illuminate\Validation\ValidationException;

/**
 * Refuses settings a task does not accept, for the save and the restore alike.
 */
final class ModelSettingsGuard
{
    public function __construct(
        private readonly ModelRegistry $registry,
    ) {}

    /**
     * @throws ValidationException Keyed on the field, one message per refused value.
     */
    public function ensureAccepted(string $key, ModelSettings $settings): void
    {
        $definition = $this->registry->find($key) ?? throw ValidationException::withMessages([
            'key' => (string) __('magic-starter::admin_ai.models.refusals.unknown_key', [
                'key' => $key,
            ]),
        ]);

        $messages = [];

        foreach ($definition->refusals($settings) as $refusal) {
            $messages[$refusal->field()] = $refusal->message($definition);
        }

        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }
    }
}
