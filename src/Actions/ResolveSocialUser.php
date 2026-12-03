<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\ConnectsSocialAccounts;
use AnilcanCakir\MagicStarter\Contracts\CreatesUsersFromProvider;
use AnilcanCakir\MagicStarter\Contracts\DisablesTwoFactorAuthentication;
use AnilcanCakir\MagicStarter\Contracts\ResolvesSocialUsers;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Social\SocialSignInRefused;
use AnilcanCakir\MagicStarter\Social\UnconfirmedLinks;
use AnilcanCakir\MagicStarter\Social\VerifiedIdentity;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Default action deciding which user a verified provider identity signs in as.
 *
 * The order is the security property. A link answers first. An address an
 * unlinked account already holds is refused and never linked, because a
 * provider's email claim does not prove the person owns that account (the
 * owner signs in and links the provider from their profile instead), with one
 * exception: an account whose address was never verified is claimed when the
 * provider vouches for that address. That proves control of the mailbox as a
 * password reset does, and the account had no stronger proof of ownership, so
 * whatever its pre-registrant could still use (the password, two-factor
 * authentication, every token, the unconfirmed links) is dropped before the
 * identity signs in. Only an identity that is new on both counts creates a user.
 *
 * Two first sign-ins of one identity can race past the empty reads. Both
 * creations run in a transaction guarded by the unique indexes on
 * `users.email` and `social_accounts (provider, provider_user_id)`, so the
 * loser's write fails and rolls back whole, and the loser answers with the
 * winner's user rather than an error.
 */
class ResolveSocialUser implements ResolvesSocialUsers
{
    public function __construct(
        protected CreatesUsersFromProvider $creator,
        protected ConnectsSocialAccounts $connector,
        protected DisablesTwoFactorAuthentication $twoFactor,
        protected UnconfirmedLinks $unconfirmedLinks,
    ) {}

    /**
     * Resolve the identity to its linked user, or create one for a new identity.
     *
     * @param  Request  $request  the sign-in request, read for locale and timezone of a new user
     * @return Authenticatable the user to issue a token for
     *
     * @throws SocialSignInRefused
     */
    public function resolve(VerifiedIdentity $identity, Request $request): Authenticatable
    {
        // 1. A linked identity signs in as its user, whatever address it reports now.
        $linked = $this->linkedUser($identity);

        if ($linked !== null) {
            return $linked;
        }

        // 2. An unlinked account holding the address is claimed when it never
        //    proved the address and the provider does; otherwise it is refused.
        $holder = $this->addressHolder($identity);

        if ($holder !== null) {
            return $this->claim($holder, $identity);
        }

        // 3. A new account needs an address to recover it by.
        if ($identity->email === null) {
            throw new SocialSignInRefused('provider_email_missing');
        }

        // 4. Create. When a concurrent first sign-in committed first, this
        //    write trips a unique index (or the connector's own read of the
        //    winner's link) and rolls back; the winner's link then answers.
        try {
            return $this->creator->create($identity, $request);
        } catch (UniqueConstraintViolationException|SocialSignInRefused $lost) {
            $winner = $this->linkedUser($identity);

            if ($winner !== null) {
                return $winner;
            }

            // A password registration took the address in the meantime.
            $holder = $this->addressHolder($identity);

            if ($holder !== null) {
                return $this->claim($holder, $identity);
            }

            throw $lost;
        }
    }

    /**
     * The user the identity is linked to, with the link re-confirmed, or null.
     */
    private function linkedUser(VerifiedIdentity $identity): ?Authenticatable
    {
        $link = MagicStarter::socialAccountModel()::query()
            ->where('provider', $identity->provider)
            ->where('provider_user_id', $identity->providerUserId)
            ->first();

        if ($link === null) {
            return null;
        }

        // The user_id foreign key cascades, so a link always has its user.
        $user = MagicStarter::userModel()::query()->findOrFail($link->user_id);

        $this->connector->connect($user, $identity);

        return $user;
    }

    /**
     * The account already holding the identity's address, or null.
     *
     * Exact comparison is enough: the identity lower-cases its address and
     * every package write path stores addresses lower-cased.
     */
    private function addressHolder(VerifiedIdentity $identity): ?Model
    {
        if ($identity->email === null) {
            return null;
        }

        return MagicStarter::userModel()::query()
            ->where('email', $identity->email)
            ->first();
    }

    /**
     * Hand the address holder over to the identity, or refuse the sign-in.
     *
     * The account is read again under a lock, so a verification link or a
     * second claim racing this one finds it either unverified or claimed. The
     * unconfirmed links are severed after the commit, because severing an
     * Apple link revokes its grant over the network.
     *
     * @throws SocialSignInRefused When the holder proved its address or the provider does not vouch for it.
     */
    private function claim(Model $holder, VerifiedIdentity $identity): Authenticatable
    {
        if (! $this->claimable($holder, $identity)) {
            throw new SocialSignInRefused('social_email_taken');
        }

        $claimed = DB::transaction(function () use ($holder, $identity): Authenticatable {
            $user = $holder->newQuery()
                ->whereKey($holder->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $this->claimable($user, $identity)) {
                throw new SocialSignInRefused('social_email_taken');
            }

            // 1. Nothing the pre-registrant set may outlive the claim: the
            //    password and the remember token, two-factor authentication
            //    (which would also lock the owner out), and every token.
            $user->forceFill([
                'password' => null,
            ])->setRememberToken(Str::random(60));
            $user->save();

            if (Features::hasTwoFactorAuthenticationFeatures()) {
                $this->twoFactor->disable($user);
            }

            if (method_exists($user, 'tokens')) {
                $user->tokens()->delete();
            }

            // 2. The identity is the owner's now, proven by its provider.
            $this->connector->connect($user, $identity, ownerConfirmed: true);

            // 3. The provider vouched for the address, so it is verified; the
            //    host's trait fires `Verified` as the verification link would.
            $user->markEmailAsVerified();

            return $user;
        });

        $this->unconfirmedLinks->sever($claimed);

        return $claimed;
    }

    /**
     * Whether the identity may claim the holder's account.
     *
     * Only a holder that verifies addresses and has not verified this one is
     * claimable, the same test that keeps a new link on it provisional; a guest
     * answers verified and is never claimed.
     *
     * @phpstan-assert-if-true Authenticatable&MustVerifyEmail $holder
     */
    private function claimable(Model $holder, VerifiedIdentity $identity): bool
    {
        return $identity->emailVerified
            && $holder instanceof Authenticatable
            && $holder instanceof MustVerifyEmail
            && ! $holder->hasVerifiedEmail();
    }
}
