<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;

/**
 * Contract for setting the minimum supported build of each platform.
 */
interface UpdatesMinimumBuilds
{
    /**
     * Validate and store the minimum builds, recording each change.
     *
     * @param  Authenticatable  $user  The staff user setting the minimums.
     * @param  array<string, mixed>  $input  `ios` and `android`, each a build number from 1 to 2147483647 or
     *                                       null for no minimum. A platform left out is not touched, and a value
     *                                       equal to the one clients already read writes nothing.
     *
     * @throws ValidationException On a value that is not a build number, or a new one above the latest
     *                             published build of its platform; keyed on the platform.
     */
    public function update(Authenticatable $user, array $input): void;
}
