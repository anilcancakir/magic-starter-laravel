<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\UpdatesAnnouncements;
use AnilcanCakir\MagicStarter\Models\Announcement;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Default announcement update action; validates and normalises like {@see CreateAnnouncement}.
 */
class UpdateAnnouncement implements UpdatesAnnouncements
{
    public function __construct(
        protected CreateAnnouncement $creator,
    ) {}

    /**
     * Validate and update the given announcement, unless it was withdrawn in the meantime.
     *
     * @param  Authenticatable  $user  The staff user updating the announcement.
     * @param  Model  $announcement  The announcement to update.
     * @param  array<string, mixed>  $input  The announcement data.
     *
     * @throws ValidationException Also when a model event of the app stopped the write.
     */
    public function update(Authenticatable $user, Model $announcement, array $input): void
    {
        $attributes = [
            ...$this->creator->attributes($input),
            'updated_by' => Announcement::actorKey($user),
        ];

        DB::transaction(static function () use ($user, $announcement, $attributes): void {
            // The caller's copy may be stale, so the stored row decides and takes the write.
            $stored = Announcement::withTrashed()->lockForUpdate()->findOrFail($announcement->getKey());

            if ($stored->trashed()) {
                throw ValidationException::withMessages([
                    'announcement' => __('magic-starter::admin_misc.announcements.withdrawn'),
                ]);
            }

            $before = $stored->historyState();

            if (! $stored->update($attributes)) {
                throw ValidationException::withMessages([
                    'announcement' => __('magic-starter::admin_misc.announcements.stopped'),
                ]);
            }

            $stored->recordChange($user, $before);

            $announcement->setRawAttributes($stored->getAttributes(), true);
        });
    }
}
