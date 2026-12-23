<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use AnilcanCakir\MagicStarter\Models\AiPromptOverride;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Contract for removing a prompt override, which returns the prompt to its code default.
 *
 * The versions of the key stay, so an override created again under it can restore one. An
 * implementation of your own calls `AiPromptOverride::keepUnversionedBody()` on the locked row first:
 * the body of an override saved before versions were kept has no other copy.
 */
interface DeletesAiPromptOverrides
{
    /**
     * Delete the given override.
     *
     * @param  Authenticatable  $actor  The staff user deleting the override.
     * @param  AiPromptOverride  $override  The override to delete.
     */
    public function delete(Authenticatable $actor, AiPromptOverride $override): void;
}
