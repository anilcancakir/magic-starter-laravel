<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Contract for revoking a user's Sanctum tokens, which signs the devices
 * holding them out.
 */
interface RevokesApiTokens
{
    /**
     * Revoke one of the user's tokens, or all of them.
     *
     * Refuses nothing: a token id the user does not own revokes nothing. A
     * password reset, an Apple notification and, with `pending-email` on, a
     * password change run it under the user's row lock, so an implementation
     * must not wait on a network call. Revoking every token also has to drop
     * the account's `push_devices` rows. Delete a token rather than mark it:
     * its device's row goes with it.
     *
     * @param  Authenticatable  $user  A user with Sanctum's `HasApiTokens`.
     * @param  string|null  $tokenId  The token to revoke; null revokes every token.
     */
    public function revoke(Authenticatable $user, ?string $tokenId = null): void;
}
