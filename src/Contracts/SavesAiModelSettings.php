<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use AnilcanCakir\MagicStarter\Models\AiModelOverride;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;

/**
 * Contract for saving the settings staff chose for one registered AI task.
 */
interface SavesAiModelSettings
{
    /**
     * Validate and save the settings of one task, and record them as its next version.
     *
     * @param  Authenticatable  $actor  The staff user saving the settings.
     * @param  array<string, mixed>  $input  The task `key`, its `model`, `fallback`, `max_tokens` and `temperature`;
     *                                       a blank fallback or temperature means none.
     *
     * @throws ValidationException On an unregistered key or a value the task does not accept, keyed on the field.
     */
    public function save(Authenticatable $actor, array $input): AiModelOverride;
}
