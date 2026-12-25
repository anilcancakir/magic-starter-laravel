<?php

namespace AnilcanCakir\MagicStarter\Support;

use AnilcanCakir\MagicStarter\Actions\LogOtpProvider;
use AnilcanCakir\MagicStarter\Contracts\SendsOtpCodes;
use AnilcanCakir\MagicStarter\Features;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;

/**
 * The address a password-less account is sent a one-time code at when it has
 * to confirm its identity.
 *
 * The code proves what signed the account in, so it stands in for the password
 * the account does not have. An email counts only once it is verified, as for
 * signing in. `PUT user/profile` changes either address without a proof, so
 * this is as strong as that endpoint: whoever holds a session can move the
 * address first, as they can before a password reset. The `pending-email`
 * feature ends that for the email, which then changes only after a proof and
 * once the new mailbox answers; the phone still changes without one.
 */
final readonly class IdentityCodeRecipient
{
    /**
     * @param  'email'|'phone'  $channel  The user column the address comes from.
     * @param  string  $address  The address as `POST auth/otp/send` reads it.
     */
    private function __construct(
        public string $channel,
        public string $address,
    ) {}

    /**
     * Null when the account confirms another way (a password, a confirmed second
     * factor, or nothing at all as a guest), or holds no address on a channel
     * that is on and delivers: the default phone sender only writes to the log.
     */
    public static function for(Authenticatable $user): ?self
    {
        if (UserPassword::isSet($user)
            || (bool) ($user->is_guest ?? false)
            || (method_exists($user, 'hasEnabledTwoFactorAuthentication') && $user->hasEnabledTwoFactorAuthentication())
        ) {
            return null;
        }

        $email = Str::lower((string) ($user->email ?? ''));

        if (Features::hasEmailOtpFeatures() && $email !== '' && ($user->email_verified_at ?? null) !== null) {
            return new self('email', $email);
        }

        $phone = self::reachablePhone($user);

        return $phone === null ? null : new self('phone', $phone);
    }

    /**
     * The account's number when a code sent to it arrives; null otherwise.
     *
     * It builds the bound sender to read its class, since the container names
     * no concrete for a closure, an instance or an extended binding. A sender
     * whose constructor throws therefore fails the caller.
     */
    public static function reachablePhone(Authenticatable $user): ?string
    {
        $phone = (string) ($user->phone ?? '');

        // The exact class: a host's own sender may extend the default one.
        return Features::hasPhoneOtpFeatures()
            && $phone !== ''
            && app(SendsOtpCodes::class)::class !== LogOtpProvider::class
                ? $phone
                : null;
    }
}
