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
 * copy of what staff wrote.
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
            DB::transaction(static function () use ($override, $keepsVersions): void {
                if ($keepsVersions) {
                    // Read again under the lock: the given model may hold a body replaced since.
                    AiPromptOverride::query()->lockForUpdate()->find($override->getKey())?->keepUnversionedBody();
                }

                if ($override->delete() === false) {
                    throw new RuntimeException("A listener cancelled the delete of the prompt [{$override->key}].");
                }
            }, self::ATTEMPTS);
        } catch (PDOException $exception) {
            throw new PromptOverrideWriteFailed($exception);
        }
    }
}
