<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use AnilcanCakir\MagicStarter\Models\BillingPlanTime;
use AnilcanCakir\MagicStarter\Support\BillingAdministrationRefused;
use AnilcanCakir\MagicStarter\Support\PlanTimeBalance;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;

/**
 * Months of a plan a billable earned from the application.
 *
 * Without a paid subscription they begin at once, behind any manual grant or
 * local trial still running. While a paid rail grants, or a store plan is
 * paused, they wait, and they begin by themselves once it has ended. Somebody
 * who subscribes while earned time runs keeps the rest, which waits again.
 * Available while `Features::planTime()` is on.
 */
interface EarnsPlanTime
{
    /**
     * Record `$months` months of `$plan`.
     *
     * @param  string  $key  the application's own id for what earned them; the same key never counts twice
     *                       for one billable
     * @return bool false when the key was already recorded, and nothing changed
     *
     * @throws InvalidArgumentException for an unknown plan, months outside 1 to 120, or an empty or long
     *                                  reason or key
     * @throws LogicException when the feature is off
     */
    public function earn(Model $billable, string $plan, int $months, string $reason, string $key): bool;

    /**
     * How many earned months wait, run and ran.
     */
    public function balance(Model $billable): PlanTimeBalance;

    /**
     * An operator takes back one trial or earned month that has not run out. A
     * taken-back trial stays used.
     *
     * @throws BillingAdministrationRefused `plan_time_over`
     * @throws InvalidArgumentException for an empty or long reason
     * @throws LogicException when the feature is off
     */
    public function takeBack(Authenticatable $actor, BillingPlanTime $time, string $reason): void;
}
