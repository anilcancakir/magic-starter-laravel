<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\RevokesApiTokens;
use AnilcanCakir\MagicStarter\Models\PushDevice;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Schema;

/**
 * Default action for revoking a user's Sanctum tokens.
 *
 * A `push_devices` row goes with the token its device reported on, by the
 * foreign key between them. Revoking every token also drops the rows tied to
 * none: a device that is signed out can no longer withdraw its own, and a row
 * left behind is still sent to. Revoking one token leaves those, because
 * nothing says which device holds it.
 */
class RevokeApiTokens implements RevokesApiTokens
{
    /**
     * Revoke one of the user's tokens, or all of them.
     *
     * Scoped through the user's own `tokens()` relation, so an id belonging to
     * another account matches nothing.
     *
     * @param  Authenticatable  $user  A user with Sanctum's `HasApiTokens`.
     * @param  string|null  $tokenId  The token to revoke; null revokes every token.
     */
    public function revoke(Authenticatable $user, ?string $tokenId = null): void
    {
        $tokens = $user->tokens();

        if ($tokenId !== null) {
            $tokens->whereKey($tokenId);
        }

        $tokens->delete();

        if ($tokenId === null && Schema::hasTable((new PushDevice)->getTable())) {
            PushDevice::query()->where('user_id', $user->getAuthIdentifier())->delete();
        }
    }
}
