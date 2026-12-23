<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\DeletesAnnouncements;
use AnilcanCakir\MagicStarter\Models\Announcement;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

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
     */
    public function delete(Authenticatable $user, Model $announcement): void
    {
        DB::transaction(static function () use ($user, $announcement): void {
            // The caller's copy may be stale, so the stored row decides and takes the write.
            $stored = Announcement::withTrashed()->lockForUpdate()->findOrFail($announcement->getKey());

            if (! $stored->trashed()) {
                // A soft delete writes only its own timestamps, so the actor is saved first.
                $stored->update(['updated_by' => Announcement::actorKey($user)]);
                $stored->delete();
            }

            $announcement->setRawAttributes($stored->getAttributes(), true);
        });
    }
}
