<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Contract for deleting an announcement.
 */
interface DeletesAnnouncements
{
    /**
     * Withdraw the given announcement. The default keeps the row as a soft delete.
     *
     * @param  Authenticatable  $user  The staff user withdrawing it, recorded as the last to change it.
     * @param  Model  $announcement  The announcement to delete.
     */
    public function delete(Authenticatable $user, Model $announcement): void;
}
