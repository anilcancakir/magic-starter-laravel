<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use AnilcanCakir\MagicStarter\Events\UserDeletionCancelled;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Contract for taking back an account deletion scheduled through
 * {@see SchedulesUserDeletion}.
 *
 * It clears the schedule of an orphan too, an account whose identity provider
 * reported it deleted: a sign-in shows that somebody still uses it.
 */
interface CancelsUserDeletion
{
    /**
     * Clear the user's deletion schedule and dispatch {@see UserDeletionCancelled}.
     *
     * Refuses nothing: an account with no schedule is left as it is and answers
     * false.
     *
     * @return bool Whether a schedule was cleared.
     */
    public function cancel(Authenticatable $user): bool;
}
