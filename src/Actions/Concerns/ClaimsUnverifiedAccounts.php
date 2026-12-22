<?php

namespace AnilcanCakir\MagicStarter\Actions\Concerns;

use AnilcanCakir\MagicStarter\Enums\DeviceCodeStatus;
use AnilcanCakir\MagicStarter\Events\UnverifiedAccountClaimed;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Models\DeviceCode;
use AnilcanCakir\MagicStarter\Models\PushDevice;
use AnilcanCakir\MagicStarter\Social\UnconfirmedLinks;
use AnilcanCakir\MagicStarter\Support\OneSignalSubscriptions;
use AnilcanCakir\MagicStarter\Support\SignInStamp;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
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
     * sign-in held to it by {@see SignInStamp}), the phone an OTP sign-in finds
     * the account by, an approved device code still waiting to be exchanged, the
     * provisional links (which would also hold the provider's one slot) and
     * every token. The tokens go last: an exchange holding a device code's lock
     * mints while this claim waits to delete the code, and only a later delete
     * sees it. {@see UnverifiedAccountClaimed} then lets the application set
     * its own rows aside.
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

        if (Features::hasPhoneOtpFeatures()) {
            $user->forceFill([
                'phone' => null,
            ]);
        }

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

        $this->releasePushDevices($user);

        Event::dispatch(new UnverifiedAccountClaimed($user, $via));

        return $severed;
    }

    /**
     * Stop the devices signed in before the claim from getting the account's pushes.
     *
     * OneSignal is asked right after the commit and before the sign-in answers:
     * a queued call could run once the claimant's own device has subscribed and
     * would delete that one too. A failure is reported, because the claim is
     * already stored.
     */
    private function releasePushDevices(Model&Authenticatable $user): void
    {
        if (Schema::hasTable((new PushDevice)->getTable())) {
            PushDevice::query()->where('user_id', $user->getAuthIdentifier())->delete();
        }

        $externalId = OneSignalSubscriptions::provisioned() ? PushDevice::externalIdFor($user) : null;

        if ($externalId === null) {
            return;
        }

        DB::afterCommit(fn () => rescue(
            fn () => app(OneSignalSubscriptions::class)->deletePushSubscriptions($externalId),
            report: true,
        ));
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
