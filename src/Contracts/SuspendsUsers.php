<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use AnilcanCakir\MagicStarter\Events\UserSuspended;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;

/**
 * Contract for suspending an account.
 *
 * The caller decides who may suspend whom; the one rule kept here is that nobody suspends
 * themselves.
 */
interface SuspendsUsers
{
    /**
     * Suspend the user, or replace the suspension that runs, and dispatch {@see UserSuspended}.
     *
     * A replaced suspension keeps the moment it began; its reason, end and note become the given
     * ones, so one that is left out is cleared.
     *
     * @param  Authenticatable  $actor  The staff user suspending the account.
     * @param  array<string, mixed>  $input  The `reason` (a value of the configured enum), and optionally
     *                                       `until` (a future date, in the app's time zone when it names
     *                                       none; without it the suspension has no end) and the internal
     *                                       `note`, which no API answer carries.
     *
     * @throws ValidationException When the input is refused or the actor is the user.
     */
    public function suspend(Authenticatable $actor, Authenticatable $user, array $input): void;
}
