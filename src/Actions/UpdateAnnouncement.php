<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\UpdatesAnnouncements;
use AnilcanCakir\MagicStarter\Models\Announcement;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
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
     * Validate and update the given announcement.
     *
     * @param  Authenticatable  $user  The staff user updating the announcement.
     * @param  Model  $announcement  The announcement to update.
     * @param  array<string, mixed>  $input  The announcement data.
     *
     * @throws ValidationException
     */
    public function update(Authenticatable $user, Model $announcement, array $input): void
    {
        $announcement->update([
            ...$this->creator->attributes($input),
            'updated_by' => Announcement::actorKey($user),
        ]);
    }
}
