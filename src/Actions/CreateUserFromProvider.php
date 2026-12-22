<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Actions\Concerns\BuildsPasswordlessAccounts;
use AnilcanCakir\MagicStarter\Contracts\ConnectsSocialAccounts;
use AnilcanCakir\MagicStarter\Contracts\CreatesUsersFromProvider;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Social\VerifiedIdentity;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Default action creating the account a new provider identity signs in as.
 *
 * Not `CreateUser`: that action validates and hashes a password, and a social
 * account has none until its owner sets one. The address counts as verified
 * only when the provider vouches for it; anything else would let an unverified
 * provider address skip the package's email verification.
 */
class CreateUserFromProvider implements CreatesUsersFromProvider
{
    use BuildsPasswordlessAccounts;

    public function __construct(
        protected ConnectsSocialAccounts $connector,
    ) {}

    /**
     * Create the user, link the identity and fire `Registered`, in one transaction.
     *
     * `Registered` fires inside the transaction so the personal team its
     * listener creates rolls back with the user when anything after it fails.
     * `Verified` follows when the provider vouched for the address, because
     * the account is born verified and never passes through the verification
     * link that would otherwise fire it.
     *
     * @param  Request  $request  read for the new user's locale and timezone
     * @return Authenticatable the created user
     */
    public function create(VerifiedIdentity $identity, Request $request): Authenticatable
    {
        return DB::transaction(function () use ($identity, $request): Authenticatable {
            // 1. Create the passwordless user. Every attribute is computed here
            //    rather than taken from input, so it is force-filled past a
            //    consumer model's `$fillable`, which rarely lists `email_verified_at`.
            $userModel = MagicStarter::userModel();
            //    A provider may send no name at all: Apple does so only on the
            //    first authorisation.
            $user = $userModel::query()->forceCreate($this->passwordlessAttributes(
                $identity->name,
                $identity->email,
                $identity->emailVerified,
                $request,
            ));

            // 2. Link the identity. The unique (provider, provider_user_id) index
            //    is what stops a concurrent first sign-in from linking twice.
            //    The link is unconfirmed when the provider did not vouch for the
            //    address, so a later proof of mailbox control can sever it.
            $this->connector->connect($user, $identity, ownerConfirmed: $identity->emailVerified);

            // 3. Let the package's listeners (the personal team) and the
            //    framework's (the verification mail) see the new account.
            Event::dispatch(new Registered($user));

            // 4. A provider-vouched address is proven already, so whatever waits
            //    on a verified address (the support desk's linking) runs now.
            if ($identity->emailVerified) {
                Event::dispatch(new Verified($user));
            }

            return $user;
        });
    }
}
