<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\DeletesAiPromptOverrides;
use AnilcanCakir\MagicStarter\Models\AiPromptOverride;
use AnilcanCakir\MagicStarter\Models\AiPromptOverrideVersion;
use AnilcanCakir\MagicStarter\Support\AiPrompts\PromptOverrideWriteFailed;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use PDOException;
use RuntimeException;

/**
 * Default prompt override deletion action.
 *
 * A body no version holds is recorded in the same transaction, so a delete never destroys the only
 * copy of what staff wrote, and so is the removal itself, with who made it.
 */
class DeleteAiPromptOverride implements DeletesAiPromptOverrides
{
    /**
     * Keeping an unversioned body can deadlock with a first save on MySQL's gap locks; the loser runs again.
     */
    private const ATTEMPTS = 3;

    /**
     * Delete the given override.
     *
     * @param  Authenticatable  $actor  The staff user deleting the override.
     * @param  AiPromptOverride  $override  The override to delete.
     *
     * @throws PromptOverrideWriteFailed When the database refused, without the body its own message holds.
     * @throws RuntimeException When a model listener cancelled the delete or the version it needs first.
     */
    public function delete(Authenticatable $actor, AiPromptOverride $override): void
    {
        $keepsVersions = AiPromptOverrideVersion::tableExists();

        try {
            DB::transaction(static function () use ($actor, $override, $keepsVersions): void {
                // Read again under the lock: the given model may hold a body replaced since, or a row
                // somebody else removed, which is no removal of this actor's. Each attempt deletes the
                // model it read: one deleted by an attempt that was rolled back no longer exists to
                // Eloquent, and its second delete would leave the row and report success.
                $stored = AiPromptOverride::query()->lockForUpdate()->find($override->getKey());

                if ($stored === null) {
                    return;
                }

                if ($keepsVersions) {
                    $stored->keepUnversionedBody();
                }

                if ($stored->delete() === false) {
                    throw new RuntimeException("A listener cancelled the delete of the prompt [{$stored->key}].");
                }

                if ($keepsVersions) {
                    $stored->recordRemoval($actor);
                }
            }, self::ATTEMPTS);
        } catch (PDOException $exception) {
            throw new PromptOverrideWriteFailed($exception);
        }

        // The caller's model stands for the deleted row: Filament drops the page's record on this.
        $override->exists = false;
    }
}
