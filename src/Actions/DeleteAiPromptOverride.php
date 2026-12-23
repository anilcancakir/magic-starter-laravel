<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\DeletesAiPromptOverrides;
use AnilcanCakir\MagicStarter\Models\AiPromptOverride;
use AnilcanCakir\MagicStarter\Models\AiPromptOverrideVersion;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

/**
 * Default prompt override deletion action.
 *
 * A body no version holds is recorded in the same transaction, so a delete never destroys the only
 * copy of what staff wrote.
 */
class DeleteAiPromptOverride implements DeletesAiPromptOverrides
{
    /**
     * Delete the given override.
     *
     * @param  Authenticatable  $actor  The staff user deleting the override.
     * @param  AiPromptOverride  $override  The override to delete.
     */
    public function delete(Authenticatable $actor, AiPromptOverride $override): void
    {
        $keepsVersions = AiPromptOverrideVersion::tableExists();

        DB::transaction(static function () use ($override, $keepsVersions): void {
            if ($keepsVersions) {
                // Read again under the lock: the given model may hold a body replaced since.
                AiPromptOverride::query()->lockForUpdate()->find($override->getKey())?->keepUnversionedBody();
            }

            $override->delete();
        });
    }
}
