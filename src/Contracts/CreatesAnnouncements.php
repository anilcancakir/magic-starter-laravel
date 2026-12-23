<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Contract for creating an announcement.
 */
interface CreatesAnnouncements
{
    /**
     * Validate and create an announcement.
     *
     * @param  Authenticatable  $user  The staff user creating it, recorded as its author.
     * @param  array<string, mixed>  $input  title and body per locale, severity, audience, platforms, dismissible,
     *                                       starts_at and ends_at.
     * @return Model The created announcement.
     */
    public function create(Authenticatable $user, array $input): Model;
}
