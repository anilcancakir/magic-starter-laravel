<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Actions\Concerns\WritesSuspensions;
use AnilcanCakir\MagicStarter\Contracts\LiftsSuspensions;
use AnilcanCakir\MagicStarter\Events\UserSuspensionLifted;
use AnilcanCakir\MagicStarter\Support\Suspensions\Suspension;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Lang;

/**
 * Default action for lifting a suspension.
 */
class LiftSuspension implements LiftsSuspensions
{
    use WritesSuspensions;

    public function lift(Authenticatable $actor, Authenticatable $user): bool
    {
        $this->refuseOwnAccount($actor, $user, (string) Lang::get('magic-starter::suspensions.refusals.own_lift'));

        $lifted = $this->writeSuspension($user, static fn (Model $locked): ?array => Suspension::of($locked) === null
            ? null
            : array_fill_keys(Suspension::COLUMNS, null));

        if ($lifted) {
            Event::dispatch(new UserSuspensionLifted($user, $actor));
        }

        return $lifted;
    }
}
