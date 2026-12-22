<?php

namespace AnilcanCakir\MagicStarter\Support;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Ties a sign-in that is finished later to the account as it was when it started.
 *
 * A handoff code, a social one-time code and a two-factor challenge outlive the
 * request that issued them, and deleting the account's tokens does not reach
 * them. Each carries this digest of the remember token, which a claim of an
 * unverified account and a password reset rotate, and is refused once it no
 * longer matches. A sign-out from the API and a password change leave it alone.
 */
final class SignInStamp
{
    /**
     * The stamp to store with a pending sign-in; a user without a remember token has one too.
     */
    public static function of(Authenticatable $user): string
    {
        return hash('sha256', (string) $user->getRememberToken());
    }

    /**
     * Whether the account is still the one the stamp was taken from; a missing stamp is not.
     */
    public static function matches(Authenticatable $user, ?string $stamp): bool
    {
        return $stamp !== null && hash_equals(self::of($user), $stamp);
    }
}
