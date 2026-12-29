<?php

namespace AnilcanCakir\MagicStarter\Actions\Concerns;

use AnilcanCakir\MagicStarter\Enums\DeviceCodeStatus;
use AnilcanCakir\MagicStarter\Events\UnverifiedAccountClaimed;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Models\DeviceCode;
use AnilcanCakir\MagicStarter\Models\PushDevice;
use AnilcanCakir\MagicStarter\Social\UnconfirmedLinks;
use AnilcanCakir\MagicStarter\Support\PendingEmail;
use AnilcanCakir\MagicStarter\Support\SignInStamp;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The rules for handing an account with an unverified address to the person who
 * proved the mailbox, shared by the social sign-in and the emailed code.
 */
trait ClaimsUnverifiedAccounts
{
    /**
     * Remove what whoever registered the account could still sign in with, and its push devices.
     *
     * That is the password, the remember token (and with it every pending
     * sign-in and running request held to it by {@see SignInStamp}), the phone
     * an OTP sign-in finds the account by, a pending email change, an approved
     * device code still waiting to be exchanged, the provisional links (which
     * would also hold the provider's one slot) and every token.
     * {@see UnverifiedAccountClaimed} then lets the application set its own rows
     * aside.
     *
     * Whatever else locks several of these rows takes the user's first and then
     * follows this order, or it could wait on a claim that waits on it.
     *
     * OneSignal is not told. A deleted subscription may not come back on the
     * owner's own phone, and both people are often one. The client unsubscribes
     * when its deleted token is refused.
     *
     * Call it inside a transaction that holds the user's row lock, before the
     * address is marked verified, and pass the result to
     * {@see UnconfirmedLinks::revokeGrants()} after the commit.
     *
     * @param  string  $via  What proved the address: `otp` or the provider's name.
     * @return Collection<int, Model> the provider links deleted
     */
    private function dropPreRegistrantAccess(
        Model&Authenticatable $user,
        UnconfirmedLinks $links,
        string $via,
    ): Collection {
        $user->forceFill([
            'password' => null,
        ])->setRememberToken(Str::random(60));

        // Also while phone codes are off: the number signs in from the day they are turned on.
        if (array_key_exists('phone', $user->getAttributes())) {
            $user->forceFill([
                'phone' => null,
            ]);
        }

        PendingEmail::clear($user);

        $user->save();

        if (Features::hasDeviceCodeFeatures()) {
            DeviceCode::query()
                ->where('user_id', $user->getKey())
                ->where('status', DeviceCodeStatus::APPROVED)
                ->delete();
        }

        $severed = $links->detach($user);

        if (method_exists($user, 'tokens')) {
            $user->tokens()->delete();
        }

        if (Schema::hasTable((new PushDevice)->getTable())) {
            PushDevice::query()->where('user_id', $user->getAuthIdentifier())->delete();
        }

        Event::dispatch(new UnverifiedAccountClaimed($user, $via));

        return $severed;
    }

    /**
     * Whether a provider already proved an owner for the holder.
     */
    private function holdsConfirmedLink(Model $holder): bool
    {
        return MagicStarter::socialAccountModel()::query()
            ->where('user_id', (string) $holder->getKey())
            ->where('owner_confirmed', true)
            ->exists();
    }

    /**
     * Whether the holder confirmed a second factor, as the sign-in response reads it.
     */
    private function guardedBySecondFactor(Model $holder): bool
    {
        return Features::hasTwoFactorAuthenticationFeatures()
            && method_exists($holder, 'hasEnabledTwoFactorAuthentication')
            && $holder->hasEnabledTwoFactorAuthentication();
    }
}
