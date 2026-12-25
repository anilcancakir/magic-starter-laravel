<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Actions\Concerns\PromotesGuests;
use AnilcanCakir\MagicStarter\Contracts\ConfirmsPendingEmails;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Social\UnconfirmedLinks;
use AnilcanCakir\MagicStarter\Support\PendingEmail;
use AnilcanCakir\MagicStarter\Support\SignInStamp;
use AnilcanCakir\MagicStarter\Support\Suspensions\Suspension;
use AnilcanCakir\MagicStarter\Support\TeamKey;
use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use SensitiveParameter;

/**
 * Default action moving an account to its pending address.
 */
class ConfirmPendingEmail implements ConfirmsPendingEmails
{
    use PromotesGuests;

    public function __construct(
        protected UnconfirmedLinks $unconfirmedLinks,
    ) {}

    public function confirmCode(Authenticatable $user, #[SensitiveParameter] string $code): bool
    {
        // A refusal leaves the closure as a value: thrown, it would roll the counted guess back.
        $moved = SignInStamp::guard($user, function (Model&Authenticatable $locked) use ($code): ?Authenticatable {
            $pending = PendingEmail::of($locked);

            if ($pending === null
                || PendingEmail::countGuess($locked) > (int) config('magic-starter.otp.max_guesses', 5)
                || ! $pending->isProvenBy($locked, $code)
            ) {
                return null;
            }

            return $this->move($locked, $pending, PendingEmail::clear(...)) ? $locked : null;
        });

        if ($moved === null) {
            return false;
        }

        $this->announce($moved);

        return true;
    }

    public function confirmLink(string $id, #[SensitiveParameter] string $token): bool
    {
        if (! TeamKey::looksLikeOne($id)) {
            return false;
        }

        // The link is its own proof, so it is not held to a sign-in as the code is.
        $moved = DB::transaction(function () use ($id, $token): Authenticatable|bool {
            $locked = MagicStarter::userModel()::query()->lockForUpdate()->find($id);

            // No middleware asks here: the route that opens the link has no session.
            if (! $locked instanceof Model
                || ! $locked instanceof Authenticatable
                || Suspension::of($locked) !== null
            ) {
                return false;
            }

            if (PendingEmail::wasProvenBy($locked, $token)) {
                return true;
            }

            $pending = PendingEmail::of($locked);

            return $pending !== null
                && $pending->isProvenBy($locked, $token)
                && $this->move($locked, $pending, PendingEmail::settle(...))
                    ? $locked
                    : false;
        });

        if ($moved instanceof Authenticatable) {
            $this->announce($moved);
        }

        return $moved !== false;
    }

    /**
     * Save the pending address as the proven one, unless another account took it or a model event stops the save.
     *
     * The write has a savepoint of its own: when a concurrent insert wins the unique index, only the write rolls
     * back, and the counted guess and the lock stay.
     *
     * @param  callable(Model): void  $end  Ends the pending change on the row before it is saved.
     */
    private function move(Model&Authenticatable $locked, PendingEmail $pending, callable $end): bool
    {
        if (PendingEmail::isUsed($locked, $pending->address)) {
            return false;
        }

        $end($locked);
        $locked->forceFill([
            'email' => $pending->address,
            'email_verified_at' => Carbon::now(),
        ]);

        try {
            return DB::transaction(function () use ($locked): bool {
                if (! $locked->save()) {
                    return false;
                }

                $this->promoteQualifyingGuest($locked);

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    /**
     * What a proven mailbox sets off, after the commit: a listener may mail or queue, and severing calls a provider.
     *
     * The links go first, so a listener that fails does not leave the sessions behind them open.
     */
    private function announce(Authenticatable $user): void
    {
        $this->unconfirmedLinks->sever($user);

        if ($user instanceof MustVerifyEmail) {
            Event::dispatch(new Verified($user));
        }
    }
}
