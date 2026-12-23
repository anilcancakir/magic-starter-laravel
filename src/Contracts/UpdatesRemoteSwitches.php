<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use AnilcanCakir\MagicStarter\Models\RemoteSwitch;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;

/**
 * Contract for turning a registered switch off or on.
 *
 * An implementation does not check that the actor is staff: the admin panel's gate does, so any
 * other caller has to authorise first. It has to write a `RemoteSwitchChange` in the same
 * transaction as the change.
 */
interface UpdatesRemoteSwitches
{
    /**
     * Validate and store the whole state of one switch, replacing the previous one.
     *
     * @param  Authenticatable  $actor  The staff user making the change.
     * @param  array<string, mixed>  $input  The switch `key` and `state` (`on`, `off`, `off_for_platforms`);
     *                                       for a platform rule its `platforms` and the optional, inclusive
     *                                       `min_build` and `max_build`; and the optional `reason` by locale.
     *                                       An editor also sends `loaded_rule_hash`, the
     *                                       `RemoteSwitchRule::hash()` of the rule it opened.
     * @return RemoteSwitch The switch, which has no row when it was untouched and saved as `on`.
     *
     * @throws ValidationException On an unregistered key, a rule that is not well formed, or a
     *                             `loaded_rule_hash` that is not the stored rule's.
     */
    public function update(Authenticatable $actor, array $input): RemoteSwitch;
}
