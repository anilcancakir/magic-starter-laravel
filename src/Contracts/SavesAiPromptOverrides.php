<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use AnilcanCakir\MagicStarter\Models\AiPromptOverride;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;

/**
 * Contract for saving the body staff chose for one registered prompt.
 *
 * Restoring an earlier version is a save of that version's body, so every way a body changes comes
 * through here. An implementation of your own leaves one `AiPromptOverrideVersion` per save, in the
 * save's transaction; without it the workbench has nothing to list or restore. Write it with
 * `AiPromptOverride::recordVersion()` on the instance you return: the edit page reads from it which
 * version is its own.
 */
interface SavesAiPromptOverrides
{
    /**
     * Validate and save the override of one prompt, creating its row or replacing its body.
     *
     * @param  Authenticatable  $actor  The staff user saving the override.
     * @param  array<string, mixed>  $input  The prompt `key`, the new `body` and the `loaded_default_hash`
     *                                       the editor opened, which proves the edit started on the current default.
     *                                       Optionally the `loaded_version`: the id of the newest version of the key
     *                                       when the editor opened, null for none. Left out, the later save wins.
     * @return AiPromptOverride The saved override.
     *
     * @throws ValidationException On an unknown key, a blank or an over-long body, a code default that changed since
     *                             the editor opened, a body that lacks a required phrase, or a `loaded_version`
     *                             that is not the newest one; all keyed on the field.
     */
    public function save(Authenticatable $actor, array $input): AiPromptOverride;
}
