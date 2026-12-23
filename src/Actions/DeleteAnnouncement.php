<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\DeletesAnnouncements;
use AnilcanCakir\MagicStarter\Models\Announcement;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Default announcement deletion action: a soft delete that records who withdrew the notice.
 */
class DeleteAnnouncement implements DeletesAnnouncements
{
    /**
     * Withdraw the given announcement. One already withdrawn keeps its time and its withdrawer.
     *
     * @param  Authenticatable  $user  The staff user deleting the announcement.
     * @param  Model  $announcement  The announcement to delete.
     *
     * @throws ValidationException When a model event of the app stopped the write.
     */
    public function delete(Authenticatable $user, Model $announcement): void
    {
        DB::transaction(static function () use ($user, $announcement): void {
            // The caller's copy may be stale, so the stored row decides and takes the write.
            $stored = Announcement::withTrashed()->lockForUpdate()->findOrFail($announcement->getKey());

            $before = $stored->trashed() ? null : $stored->historyState();

            // A soft delete writes only its own timestamps, so the actor is saved first; the
            // refusal rolls that back, or a notice still live would name a withdrawer.
            if (! $stored->trashed()
                && (! $stored->update(['updated_by' => Announcement::actorKey($user)]) || ! $stored->delete())
            ) {
                throw ValidationException::withMessages([
                    'announcement' => __('magic-starter::admin_misc.announcements.stopped'),
                ]);
            }

            $stored->recordChange($user, $before);

            $announcement->setRawAttributes($stored->getAttributes(), true);
        });
    }
}
