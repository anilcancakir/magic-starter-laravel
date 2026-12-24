<?php

namespace AnilcanCakir\MagicStarter\Events;

use AnilcanCakir\MagicStarter\Support\Suspensions\Suspension;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Staff suspended an account, or changed the reason, the end or the note of a suspension that runs.
 *
 * The package sends no mail and closes no open socket: a host that wants either listens here. Read
 * the state with {@see Suspension::of()}. Dispatched after the enclosing transaction commits.
 */
class UserSuspended implements ShouldDispatchAfterCommit
{
    /**
     * @param  Authenticatable  $user  The account, its suspension already stored.
     * @param  Authenticatable  $actor  The staff user who made the change.
     */
    public function __construct(
        public readonly Authenticatable $user,
        public readonly Authenticatable $actor,
    ) {}
}
