<?php

namespace AnilcanCakir\MagicStarter\Listeners;

use AnilcanCakir\MagicStarter\Events\Billing\EntitlementApplied;
use AnilcanCakir\MagicStarter\Models\BillingPlanTime;
use AnilcanCakir\MagicStarter\Support\PlanTimeSettlement;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Settles a billable's plan time the moment its entitlement changed, so earned
 * months begin when a subscription ends and wait when one starts, without
 * waiting for the hourly command.
 *
 * The recorder dispatches after commit and reports a listener's failure, so a
 * fault here never fails the webhook that changed the entitlement.
 */
class SettlePlanTime
{
    public function __construct(protected PlanTimeSettlement $settlement) {}

    public function handle(EntitlementApplied $event): void
    {
        $record = $event->record();
        $type = (string) $record->billable_type;
        $class = Relation::getMorphedModel($type) ?? $type;

        if (! is_subclass_of($class, Model::class)) {
            return;
        }

        $billable = (new $class)->newQuery()->whereKey($record->billable_id)->first();

        if ($billable instanceof Model && BillingPlanTime::forBillable($billable)->open()->exists()) {
            $this->settlement->settle($billable);
        }
    }
}
