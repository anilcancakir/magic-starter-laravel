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
     *                                       a blank fallback or temperature means none. The optional
     *                                       `loaded_version` is the number of the latest version the caller read
     *                                       before editing, 0 for a task without one; leave it out to overwrite
     *                                       whatever is stored.
     *
     * @throws ValidationException On an unregistered key or a value the task does not accept, keyed on the field,
     *                             and on `loaded_version` when the task has changed since that version.
     */
    public function save(Authenticatable $actor, array $input): AiModelOverride;
}
