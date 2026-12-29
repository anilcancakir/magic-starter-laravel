<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\CompletesPendingSignUps;
use AnilcanCakir\MagicStarter\Contracts\CreatesUsers;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Models\PendingSignUp;
use AnilcanCakir\MagicStarter\Support\PendingSignUps;
use AnilcanCakir\MagicStarter\Support\TeamKey;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Default action creating the account of a proven sign-up through {@see CreatesUsers}.
 *
 * Every proof locks all sign-ups of the address in key order, so two proofs of one address run one after the other
 * and the second finds the account the first one made.
 */
class CompletePendingSignUp implements CompletesPendingSignUps
{
    public function __construct(
        protected PendingSignUps $signUps,
    ) {}

    public function byLink(string $id, #[SensitiveParameter] string $token): Authenticatable|bool
    {
        if (! TeamKey::looksLikeOne($id)) {
            return false;
        }

        $email = PendingSignUps::live()->whereKey($id)->value('email');

        if (! is_string($email)) {
            return false;
        }

        $outcome = $this->locked($email, function (Collection $rows) use ($id, $token): Authenticatable|bool {
            $signUp = $rows->find($id);

            if (! $signUp instanceof PendingSignUp || ! PendingSignUps::isLinkOf($signUp, $token)) {
                return false;
            }

            if ($signUp->completed_at !== null) {
                return true;
            }

            return $this->complete($signUp, $rows, $signUp->password, byLink: true) ?? false;
        });

        return $outcome instanceof Authenticatable ? $this->announce($outcome) : $outcome;
    }

    public function byReset(
        string $email,
        #[SensitiveParameter] string $token,
        #[SensitiveParameter] string $password,
    ): bool {
        // Hashed outside the lock, and whether or not there is a sign-up to take it.
        $hash = app('hash')->make($password);
        $found = $this->signUps->findByReset($email, $token);

        if ($found === null) {
            return false;
        }

        $user = $this->locked($email, function (Collection $rows) use ($found, $hash): ?Authenticatable {
            $signUp = $rows->find($found->getKey());

            if (! $signUp instanceof PendingSignUp || $signUp->reset_hash !== $found->reset_hash) {
                return null;
            }

            return $this->complete($signUp, $rows, $hash, byLink: false);
        });

        if (! $user instanceof Authenticatable) {
            return false;
        }

        $this->announce($user);

        return true;
    }

    public function byCode(string $email): void
    {
        $user = $this->locked($email, function (Collection $rows): ?Authenticatable {
            $signUp = $rows->whereNull('completed_at')->sortByDesc('created_at')->first();

            return $signUp instanceof PendingSignUp
                ? $this->complete($signUp, $rows, null, byLink: false)
                : null;
        });

        if ($user instanceof Authenticatable) {
            $this->announce($user);
        }
    }

    /**
     * @template TResult
     *
     * @param  callable(Collection<int, PendingSignUp>): TResult  $proof
     * @return TResult
     */
    private function locked(string $email, callable $proof): mixed
    {
        return DB::transaction(fn () => $proof(
            PendingSignUps::of($email, PendingSignUps::live()->orderBy('id')->lockForUpdate()),
        ));
    }

    /**
     * Create the account of one sign-up and end the others of its address.
     *
     * The link is the registrant's own proof, so its handle stays for one swap. Only the mailbox owner can prove an
     * address by a reset or a code, and may not be who started the sign-up: then every handle of the address ends,
     * whether or not an account held it, and no sign-in credential the registration chose reaches the account. A link
     * opened while another sign-up waits for the address counts as such a proof.
     *
     * @param  Collection<int, PendingSignUp>  $rows  Every sign-up of the address, locked.
     * @return Authenticatable|null Null when an account holds the address already.
     */
    private function complete(
        PendingSignUp $signUp,
        Collection $rows,
        ?string $passwordHash,
        bool $byLink,
    ): ?Authenticatable {
        $isRegistrants = $byLink
            && $rows->whereNull('completed_at')->whereNotNull('handle_hash')->count() === 1;

        if ($byLink && ! $isRegistrants) {
            $passwordHash = null;
        }

        $user = PendingSignUps::isUsed($signUp->email)
            ? null
            : $this->create($signUp, $passwordHash, $isRegistrants);

        foreach ($rows as $row) {
            $row->forceFill([
                'link_hash' => $user !== null && $byLink && $row->is($signUp) ? $row->link_hash : null,
                'handle_hash' => $isRegistrants ? $row->handle_hash : null,
                'reset_hash' => null,
                'reset_expires_at' => null,
            ])->save();
        }

        if ($user !== null) {
            $signUp->forceFill([
                'completed_at' => Carbon::now(),
                'user_id' => $user->getAuthIdentifier(),
                'stamp' => PendingSignUps::stampOf($user),
                'password' => null,
                'input' => null,
            ])->save();
        }

        return $user;
    }

    /**
     * The creator gets a password nobody knows, then the account gets the hash the registration stored.
     *
     * The write has a savepoint of its own, so an account another request made just now leaves the lock in place.
     */
    private function create(PendingSignUp $signUp, ?string $passwordHash, bool $isRegistrants): ?Authenticatable
    {
        $placeholder = 'Aa1-' . Str::random(40);
        // Every proof is of the mailbox alone, so a phone that signs in by a code is left for its owner to add.
        $dropped = match (true) {
            ! $isRegistrants => ['phone', 'subscribe_newsletter'],
            Features::hasPhoneOtpFeatures() => ['phone'],
            default => [],
        };
        $input = [
            ...Arr::except($signUp->input ?? [], $dropped),
            'email' => $signUp->email,
            'password' => $placeholder,
            'password_confirmation' => $placeholder,
            'email_verified_at' => Carbon::now(),
        ];

        // A phone another account took since the registration is left off rather than refused.
        if (isset($input['phone']) && MagicStarter::userModel()::query()
            ->withoutGlobalScopes()
            ->where('phone', $input['phone'])
            ->exists()
        ) {
            unset($input['phone']);
        }

        try {
            return DB::transaction(function () use ($input, $passwordHash): Authenticatable {
                $user = app(CreatesUsers::class)->create($input);

                if ($user instanceof Model) {
                    // Raw, so a `hashed` cast does not hash the hash.
                    $user->setRawAttributes([...$user->getAttributes(), 'password' => $passwordHash]);
                    $user->forceFill(['email_verified_at' => $input['email_verified_at']])->save();
                }

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            return null;
        } catch (ValidationException $refusal) {
            if (PendingSignUps::isUsed($signUp->email)) {
                return null;
            }

            throw $refusal;
        }
    }

    /**
     * What a new account with a proven address sets off, after the commit, as a registration does.
     */
    private function announce(Authenticatable $user): Authenticatable
    {
        event(new Registered($user));

        if ($user instanceof MustVerifyEmail && $user->hasVerifiedEmail()) {
            event(new Verified($user));
        }

        return $user;
    }
}
