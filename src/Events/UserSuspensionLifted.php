<?php

namespace AnilcanCakir\MagicStarter\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Staff lifted a suspension before its end.
 *
 * Not fired for a suspension that ends by itself: nothing runs at that moment, the account is simply
 * no longer refused. Dispatched after the enclosing transaction commits.
 */
class UserSuspensionLifted implements ShouldDispatchAfterCommit
{
    /**
     * @param  Authenticatable  $user  The account, its suspension already cleared.
     * @param  Authenticatable  $actor  The staff user who lifted it.
     */
    public function __construct(
        public readonly Authenticatable $user,
        public readonly Authenticatable $actor,
    ) {}
}
