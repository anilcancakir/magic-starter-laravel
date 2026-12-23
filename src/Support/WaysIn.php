<?php

namespace AnilcanCakir\MagicStarter\Support;

use AnilcanCakir\MagicStarter\Actions\ResolveOtpUser;
use AnilcanCakir\MagicStarter\Contracts\ResolvesOtpUsers;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Whether anybody can still sign in to an account.
 *
 * Asked when an identity provider reports its account deleted, and again before
 * the purge deletes one on that ground. A deletion cannot be undone, so a doubt
 * keeps the account: a phone number counts although nobody proved it.
 */
final class WaysIn
{
    /**
     * Whether a password, an active provider link or a one-time code opens the account.
     */
    public static function remain(Authenticatable $user): bool
    {
        return UserPassword::isSet($user)
            || self::byMailedCode($user)
            || self::byPhoneCode($user)
            || self::byProvider($user);
    }

    /**
     * The address is proven, and the mail arrives.
     *
     * A guest is signed in by no mailed code. Apple's relay stops forwarding
     * with the Apple account it belonged to; an iCloud address may outlive it,
     * so it counts.
     */
    private static function byMailedCode(Authenticatable $user): bool
    {
        return Features::hasEmailOtpFeatures()
            && ! ($user->is_guest ?? false)
            && ($user->email ?? '') !== ''
            && ($user->email_verified_at ?? null) !== null
            && ! Str::endsWith(Str::lower($user->email), '@privaterelay.appleid.com');
    }

    /**
     * A code reaches the number and opens this account, not another one on the same number.
     *
     * Which account an application's own resolver opens is not known without
     * signing somebody in, so with one bound the number keeps every holder.
     */
    private static function byPhoneCode(Authenticatable $user): bool
    {
        $phone = IdentityCodeRecipient::reachablePhone($user);

        if ($phone === null) {
            return false;
        }

        return app(ResolvesOtpUsers::class)::class !== ResolveOtpUser::class
            || ResolveOtpUser::firstOn('phone', $phone)?->getKey() === $user->getAuthIdentifier();
    }

    private static function byProvider(Authenticatable $user): bool
    {
        $links = MagicStarter::socialAccountModel();

        return Schema::hasTable((new $links)->getTable())
            && $links::query()
                ->where('user_id', $user->getAuthIdentifier())
                ->whereNull('revoked_at')
                ->exists();
    }
}
