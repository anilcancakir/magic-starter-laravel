<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use AnilcanCakir\MagicStarter\Enums\LocalTrialOutcome;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A trial the application starts itself: no card and no store, once in a
 * billable's life.
 *
 * The entitlement reads `provider: manual` and `status: trialing`, and stops
 * entitling at its end whether or not a job has run. Available while
 * `Features::planTime()` is on.
 */
interface StartsLocalTrials
{
    /**
     * Start the trial of `magic-starter.billing.local_trial` for the billable.
     *
     * Nothing starts, and the trial is not used up, while a paid rail, a manual
     * grant or a plan the application wrote itself is active, a store plan is
     * paused or earned months are still to run.
     *
     * @throws LogicException when the feature is off or the configured trial is invalid
     */
    public function start(Model $billable): LocalTrialOutcome;

    /**
     * Whether the billable ever started its local trial.
     */
    public function used(Model $billable): bool;
}
