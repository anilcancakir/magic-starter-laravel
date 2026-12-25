<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Contract for updating user passwords.
 */
interface UpdatesUserPasswords
{
    /**
     * Validate and update the given user's password.
     *
     * With the `pending-email` feature on, a change (not a guest's first
     * password) also has to rotate the remember token, drop the pending email
     * change and the approved device codes, and revoke every token but the one
     * `$user` is signed in with. Nothing does that for an implementation of the
     * host's own.
     *
     * @param  Authenticatable  $user  The user whose password to update; it stays usable for the rest of the request.
     * @param  array<string, mixed>  $input  The validated password data.
     */
    public function update(Authenticatable $user, array $input): void;
}
