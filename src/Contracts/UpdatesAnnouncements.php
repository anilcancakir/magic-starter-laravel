<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Contract for updating an announcement.
 */
interface UpdatesAnnouncements
{
    /**
     * Validate and update the given announcement.
     *
     * @param  Authenticatable  $user  The staff user changing it, recorded as the last to do so.
     * @param  Model  $announcement  The announcement to update.
     * @param  array<string, mixed>  $input  The whole announcement, as {@see CreatesAnnouncements::create()} takes it.
     */
    public function update(Authenticatable $user, Model $announcement, array $input): void;
}
