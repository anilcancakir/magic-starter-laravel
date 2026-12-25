<?php

namespace AnilcanCakir\MagicStarter\Support;

use AnilcanCakir\MagicStarter\MagicStarter;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Ties work that finishes later to the account as it was when it started.
 *
 * A handoff code, a social one-time code and a two-factor challenge outlive the
 * request that issued them, and deleting the account's tokens does not reach
 * them. Each carries this digest of the remember token, which a claim of an
 * unverified account and a password reset rotate, and is refused once it no
 * longer matches. A request that was already running then has the same problem
 * with the user it loaded, which is what {@see self::guard()} settles.
 *
 * With the `pending-email` feature on a password change rotates it too, except a
 * guest's first password; with the feature off it leaves the token alone, as an
 * API sign-out always does. A session guard's logout rotates it. A user model
 * whose `getRememberTokenName()` is empty has nothing to rotate, so every stamp
 * of it matches and this protection is off.
 */
final class SignInStamp
{
    /**
     * The stamp to store with a pending sign-in; a user without a remember token has one too.
     */
    public static function of(Model|Authenticatable $user): string
    {
        return hash('sha256', $user instanceof Authenticatable ? (string) $user->getRememberToken() : '');
    }

    /**
     * Whether the account is still the one the stamp was taken from; a missing stamp is not.
     */
    public static function matches(Model|Authenticatable $user, ?string $stamp): bool
    {
        return $stamp !== null && hash_equals(self::of($user), $stamp);
    }

    /**
     * Run a credential write only if the account is still the one `$user` was loaded from.
     *
     * The write runs in a transaction that holds the user's row lock, taken
     * before any other: a claim locks the user, then its device codes, links and
     * tokens. So either the write commits first and the claim removes it, or it
     * is refused. Keep network calls and mails out of it.
     *
     * @template TResult
     *
     * @param  Model|Authenticatable  $user  the instance the request has worked with, not a fresh read
     * @param  Closure(Model&Authenticatable): TResult  $write  receives the locked row
     * @return TResult
     *
     * @throws AuthenticationException When the account was claimed, reset or deleted since.
     */
    public static function guard(Model|Authenticatable $user, Closure $write): mixed
    {
        $stamp = self::of($user);

        return DB::transaction(function () use ($user, $write, $stamp): mixed {
            $locked = MagicStarter::userModel()::query()
                ->whereKey($user instanceof Model ? $user->getKey() : $user->getAuthIdentifier())
                ->lockForUpdate()
                ->first();

            if (! $locked instanceof Model
                || ! $locked instanceof Authenticatable
                || ! self::matches($locked, $stamp)
            ) {
                throw new AuthenticationException;
            }

            return $write($locked);
        });
    }
}
