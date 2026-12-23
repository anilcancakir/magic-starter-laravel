<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Actions\Concerns\BuildsPasswordlessAccounts;
use AnilcanCakir\MagicStarter\Actions\Concerns\ClaimsUnverifiedAccounts;
use AnilcanCakir\MagicStarter\Actions\Exceptions\OtpSignInRefused;
use AnilcanCakir\MagicStarter\Contracts\ResolvesOtpUsers;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Social\UnconfirmedLinks;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Default action deciding which user a verified one-time code signs in as.
 *
 * It treats an account whose email was never verified as {@see ResolveSocialUser}
 * does: the code proves the mailbox, so the account is claimed after dropping
 * whatever its earlier registrant could still use. A phone carries no verified
 * state, so its holder signs in as it is.
 */
class ResolveOtpUser implements ResolvesOtpUsers
{
    use BuildsPasswordlessAccounts;
    use ClaimsUnverifiedAccounts;

    public function __construct(
        protected UnconfirmedLinks $unconfirmedLinks,
    ) {}

    /**
     * Resolve the recipient to its user, or create one when registration is on.
     *
     * @param  'email'|'phone'  $field  The user column the recipient is looked up in.
     * @param  string  $recipient  A phone number in E.164 format or a lower-cased email address.
     * @param  string|null  $name  The name for a new account; an existing one keeps its own.
     * @param  Request  $request  Read for the locale and timezone of a new user.
     * @return Model|null The user to sign in, or null when nobody holds the recipient and registration is off.
     *
     * @throws OtpSignInRefused When the account holding the address cannot be handed over by a code.
     */
    public function resolve(string $field, string $recipient, ?string $name, Request $request): ?Model
    {
        $holder = $this->holder($field, $recipient);

        if ($holder === null) {
            if (! Features::hasOtpRegistration()) {
                return null;
            }

            // Another sign-up may take the address between the read and the
            // insert; the code proves the recipient all the same, so the
            // winner's account answers. With no winner to be found the index
            // holds a row the query hides, such as a soft-deleted account.
            try {
                return $this->create($field, $recipient, $name, $request);
            } catch (UniqueConstraintViolationException $lost) {
                $holder = $this->holder($field, $recipient) ?? throw new OtpSignInRefused(previous: $lost);
            }
        }

        return $field === 'email' ? $this->proven($holder) : $holder;
    }

    /**
     * The account a code to the recipient opens, or null.
     *
     * A phone has no unique index in every application, and a code opens the account with the lowest key on it only.
     *
     * @param  'email'|'phone'  $field
     */
    public static function firstOn(string $field, string $recipient): ?Model
    {
        $userModel = MagicStarter::userModel();

        return $userModel::query()
            ->where($field, $recipient)
            ->orderBy((new $userModel)->getKeyName())
            ->first();
    }

    /**
     * The account on the recipient, or null.
     *
     * The database decides what it calls equal, and MySQL's default collation
     * calls `gmàil.com` equal to `gmail.com`. The code proved only the address it
     * was mailed to, so a row with another one is refused.
     *
     * @throws OtpSignInRefused
     */
    private function holder(string $field, string $recipient): ?Model
    {
        $holder = self::firstOn($field, $recipient);

        if ($holder !== null
            && $field === 'email'
            && Str::lower((string) $holder->getAttribute('email')) !== $recipient
        ) {
            throw new OtpSignInRefused;
        }

        return $holder;
    }

    /**
     * Create the passwordless account and announce it, in one transaction.
     *
     * `Registered` fires inside it so the personal team its listener creates
     * rolls back with the user. Force-filled, because a consumer model's
     * `$fillable` rarely lists `email_verified_at`.
     */
    private function create(string $field, string $recipient, ?string $name, Request $request): Model
    {
        $isEmail = $field === 'email';

        return DB::transaction(function () use ($field, $recipient, $name, $request, $isEmail): Model {
            $user = MagicStarter::userModel()::query()->forceCreate([
                ...$this->passwordlessAttributes($name, $isEmail ? $recipient : null, $isEmail, $request),
                $field => $recipient,
            ]);

            Event::dispatch(new Registered($user));

            if ($isEmail) {
                Event::dispatch(new Verified($user));
            }

            return $user;
        });
    }

    /**
     * The account the mailbox owner may sign in to, claimed first when its address was never verified.
     *
     * An account that confirmed a second factor is returned unclaimed: the
     * sign-in meets the challenge, and only its owner passes that.
     *
     * @throws OtpSignInRefused
     */
    private function proven(Model $holder): Model
    {
        // A guest may type any address, and its device id keeps opening the
        // row; the package's trait calls a guest verified, so this comes first.
        if ((bool) $holder->getAttribute('is_guest')) {
            throw new OtpSignInRefused;
        }

        // A model without the contract cannot be claimed, so an address nobody
        // proved may still belong to whoever typed it in.
        if (! $holder instanceof MustVerifyEmail
            && $holder->getAttribute('email_verified_at') === null
            && ! $this->guardedBySecondFactor($holder)
        ) {
            throw new OtpSignInRefused;
        }

        if ($this->settled($holder)) {
            return $holder;
        }

        /** @var Collection<int, Model> $severed */
        $severed = new Collection;

        $claimed = DB::transaction(function () use ($holder, &$severed): Model {
            // 1. Re-read under the lock, by the address too: a verification link,
            //    another claim or an email change may have committed since.
            $user = $holder->newQuery()
                ->whereKey($holder->getKey())
                ->where('email', $holder->getAttribute('email'))
                ->lockForUpdate()
                ->first();

            if ($user === null) {
                throw new OtpSignInRefused;
            }

            if ($this->settled($user)) {
                return $user;
            }

            // 2. A confirmed link means a provider proved an owner before the
            //    address changed; the mailbox alone must not take that account.
            if ($this->ownedThroughProvider($user)) {
                throw new OtpSignInRefused;
            }

            // 3. Hand the account over, with its address verified.
            $severed = $this->dropPreRegistrantAccess($user, $this->unconfirmedLinks, 'otp');
            $user->markEmailAsVerified();

            return $user;
        });

        $this->unconfirmedLinks->revokeGrants($severed);

        return $claimed;
    }

    /**
     * Whether the account signs in as it is, with nothing to claim.
     *
     * @phpstan-assert-if-false Authenticatable&MustVerifyEmail $user
     */
    private function settled(Model $user): bool
    {
        return ! $user instanceof Authenticatable
            || ! $user instanceof MustVerifyEmail
            || $user->hasVerifiedEmail()
            || $this->guardedBySecondFactor($user);
    }

    /**
     * Whether a provider proved an owner, on an install that has the links table at all.
     */
    private function ownedThroughProvider(Model $user): bool
    {
        return Schema::hasTable((new (MagicStarter::socialAccountModel()))->getTable())
            && $this->holdsConfirmedLink($user);
    }
}
