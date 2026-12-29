<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Actions\Concerns\ClaimsUnverifiedAccounts;
use AnilcanCakir\MagicStarter\Contracts\ConnectsSocialAccounts;
use AnilcanCakir\MagicStarter\Contracts\CreatesUsersFromProvider;
use AnilcanCakir\MagicStarter\Contracts\ResolvesSocialUsers;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Social\SocialLinkConfirmationRequired;
use AnilcanCakir\MagicStarter\Social\SocialSignInRefused;
use AnilcanCakir\MagicStarter\Social\UnconfirmedLinks;
use AnilcanCakir\MagicStarter\Social\VerifiedIdentity;
use AnilcanCakir\MagicStarter\Support\SignInStamp;
use AnilcanCakir\MagicStarter\Support\SocialLinkConfirmations;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Collection;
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
 * With `social-link-confirmation` on, a refusal of a verified address becomes a
 * question to the mailbox: the holder is mailed a link, and nothing is linked
 * until it is confirmed (see {@see SocialLinkConfirmations}).
 *
 * Two first sign-ins of one identity can race past the empty reads. Both
 * creations run in a transaction guarded by the unique indexes on
 * `users.email` and `social_accounts (provider, provider_user_id)`, so the
 * loser's write fails and rolls back whole, and the loser answers with the
 * winner's user rather than an error.
 */
class ResolveSocialUser implements ResolvesSocialUsers
{
    use ClaimsUnverifiedAccounts;

    /**
     * The request attribute naming the account this resolver created while serving the request.
     *
     * A mark on the request rather than `wasRecentlyCreated`, which a creator
     * that answers with `fresh()` loses, and rather than a changed return type,
     * since `resolve()` is a contract applications implement.
     */
    private const CREATED_USER_ATTRIBUTE = 'magic-starter.social_user_created';

    public function __construct(
        protected CreatesUsersFromProvider $creator,
        protected ConnectsSocialAccounts $connector,
        protected UnconfirmedLinks $unconfirmedLinks,
    ) {}

    /**
     * Whether resolving for this request is what created the user: false for a
     * linked or claimed account and for the loser of two racing first sign-ins.
     */
    public static function createdDuring(Request $request, Authenticatable $user): bool
    {
        return $request->attributes->get(self::CREATED_USER_ATTRIBUTE) === (string) $user->getAuthIdentifier();
    }

    /**
     * Resolve the identity to its linked user, or create one for a new identity.
     *
     * @param  Request  $request  the sign-in request, read for locale and timezone of a new user
     * @return Authenticatable the user to issue a token for
     *
     * @throws SocialSignInRefused
     * @throws AuthenticationException When the account was claimed or reset while this ran.
     */
    public function resolve(VerifiedIdentity $identity, Request $request): Authenticatable
    {
        // 1. A linked identity signs in as its user, whatever address it reports now.
        $linked = $this->linkedUser($identity);

        if ($linked !== null) {
            return $linked;
        }

        // With a sign-up that waits or a mailed confirmation, an address the provider did not vouch for is
        // refused before anything is looked up, the same whether an account holds it.
        if ((Features::hasPendingSignUpFeatures() || Features::hasSocialLinkConfirmationFeatures())
            && $identity->email !== null
            && ! $identity->emailVerified
        ) {
            throw new SocialSignInRefused('social_email_unverified');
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
            $created = $this->creator->create($identity, $request);
            $request->attributes->set(self::CREATED_USER_ATTRIBUTE, (string) $created->getAuthIdentifier());

            return $created;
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

        // A claim may have deleted the link since it was read, and connecting
        // would create it again on an account that is somebody else's now.
        return SignInStamp::guard($user, function () use ($link, $user, $identity): ?Authenticatable {
            if ($link->newQuery()->whereKey($link->getKey())->doesntExist()) {
                return null;
            }

            $this->connector->connect($user, $identity);

            return $user;
        });
    }

    /**
     * The account already holding the identity's address, or null.
     *
     * The identity lower-cases its address and every package write path stores
     * addresses lower-cased. The database decides what else it calls equal, so
     * the answer can be a lookalike, which {@see self::claimable()} refuses.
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
     * Apple grants of the severed links are revoked after the commit, because
     * that revocation goes over the network.
     *
     * @throws SocialSignInRefused When the holder is not claimable, see {@see self::claimable()}.
     */
    private function claim(Model $holder, VerifiedIdentity $identity): Authenticatable
    {
        if (! $this->claimable($holder, $identity)) {
            return $this->refuseHeld($holder, $identity);
        }

        /** @var Collection<int, Model> $severed */
        $severed = new Collection;

        $claimed = DB::transaction(function () use ($holder, $identity, &$severed): ?Authenticatable {
            // 1. Re-read under the lock, by the address too: an email change
            //    committed since the first read leaves nothing to claim.
            $user = $holder->newQuery()
                ->whereKey($holder->getKey())
                ->where('email', $identity->email)
                ->lockForUpdate()
                ->first();

            // 2. The same race, settled while this claim waited on the lock.
            if ($user === null || ! $this->claimable($user, $identity)) {
                return null;
            }

            // 3. Nothing the pre-registrant set may outlive the claim.
            $severed = $this->dropPreRegistrantAccess($user, $this->unconfirmedLinks, $identity->provider);

            // 4. The identity is the owner's now, proven by its provider.
            $this->connector->connect($user, $identity, ownerConfirmed: true);

            // 5. The provider vouched for the address, so it is verified; the
            //    package's `MustVerifyEmail` trait fires `Verified` as the
            //    verification link would.
            $user->markEmailAsVerified();

            return $user;
        });

        $this->unconfirmedLinks->revokeGrants($severed);

        // Refused outside the transaction: a confirmation asked for here must outlive the refusal.
        return $claimed ?? $this->refuseHeld($holder->fresh() ?? $holder, $identity);
    }

    /**
     * Answer for an address whose holder cannot be claimed.
     *
     * A sign-in of this very identity may have claimed or linked the account
     * since the resolver's own link read; that link answers instead of a refusal.
     *
     * @throws SocialSignInRefused `social_email_taken`, or {@see SocialLinkConfirmationRequired} once the holder
     *                             was mailed.
     * @throws AuthenticationException When the account was claimed or reset while this ran.
     */
    private function refuseHeld(Model $holder, VerifiedIdentity $identity): Authenticatable
    {
        $linked = $this->linkedUser($identity);

        if ($linked !== null) {
            return $linked;
        }

        if (! $this->confirmableByMail($holder, $identity)) {
            throw new SocialSignInRefused('social_email_taken');
        }

        // Resolved here rather than in the constructor, which a subclass may call.
        [$confirmation, $handle] = app(SocialLinkConfirmations::class)->start($holder, $identity);

        throw new SocialLinkConfirmationRequired($confirmation, $handle);
    }

    /**
     * Whether a mail to the holder could end in a link.
     *
     * The mail goes to the holder's own address, so it has to be exactly the one
     * the provider verified, and an account that already has an identity of this
     * provider has no place for a second. The holder has to have proved that
     * address itself: confirming joins the identity to the account as it is,
     * with every way its creator has into it.
     *
     * @phpstan-assert-if-true Model&Authenticatable $holder
     */
    private function confirmableByMail(Model $holder, VerifiedIdentity $identity): bool
    {
        return Features::hasSocialLinkConfirmationFeatures()
            && $identity->emailVerified
            && $holder instanceof Authenticatable
            && Str::lower((string) $holder->getAttribute('email')) === $identity->email
            && $this->provedItsAddress($holder)
            && MagicStarter::socialAccountModel()::query()
                ->where('user_id', (string) $holder->getKey())
                ->where('provider', $identity->provider)
                ->doesntExist();
    }

    /**
     * Whether the account is no guest and its address was proven.
     *
     * Read off the columns: the package's `MustVerifyEmail` trait answers
     * verified for a guest, and a user model need not implement the contract.
     */
    private function provedItsAddress(Model $holder): bool
    {
        $attributes = $holder->getAttributes();

        return ($attributes['email_verified_at'] ?? null) !== null && ! ($attributes['is_guest'] ?? false);
    }

    /**
     * Whether the identity may claim the holder's account.
     *
     * The provider vouched for one address, and MySQL's default collation calls
     * `gmàil.com` equal to `gmail.com`, so the stored one has to match exactly.
     * Only a holder that verifies addresses and has not verified this one is
     * claimable, the same test that keeps a new link on it provisional; the
     * package's trait answers verified for a guest, which is never claimed. A
     * confirmed second factor also refuses: a sign-in never skips it, and a
     * password reset by the same mailbox owner still meets the challenge. So
     * does a confirmed link: a provider proved an owner for this account
     * already (its address was verified once and has since changed), and the
     * claim would hand that owner's account to another mailbox.
     *
     * @phpstan-assert-if-true Authenticatable&MustVerifyEmail $holder
     */
    private function claimable(Model $holder, VerifiedIdentity $identity): bool
    {
        return $identity->emailVerified
            && Str::lower((string) $holder->getAttribute('email')) === $identity->email
            && $holder instanceof Authenticatable
            && $holder instanceof MustVerifyEmail
            && ! $holder->hasVerifiedEmail()
            && ! $this->guardedBySecondFactor($holder)
            && ! $this->holdsConfirmedLink($holder);
    }
}
