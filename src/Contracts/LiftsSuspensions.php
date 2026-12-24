<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use AnilcanCakir\MagicStarter\Events\UserSuspensionLifted;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;

/**
 * Contract for ending a suspension made through {@see SuspendsUsers} before its end.
 */
interface LiftsSuspensions
{
    /**
     * Clear the user's suspension and dispatch {@see UserSuspensionLifted}.
     *
     * An account that is not suspended, one whose suspension has already ended included, is left as
     * it is and answers false.
     *
     * @param  Authenticatable  $actor  The staff user lifting the suspension.
     * @return bool Whether a suspension was lifted.
     *
     * @throws ValidationException When the actor is the user.
     */
    public function lift(Authenticatable $actor, Authenticatable $user): bool;
}
