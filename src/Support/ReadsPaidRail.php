<?php

namespace AnilcanCakir\MagicStarter\Support;

use AnilcanCakir\MagicStarter\Enums\BillingProvider;
use AnilcanCakir\MagicStarter\Enums\PlanStatus;
use AnilcanCakir\MagicStarter\Models\BillingGrant;
use AnilcanCakir\MagicStarter\Models\BillingPlanTime;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * What the package's own writers ask before they put a plan on a billable
 * without a payment: who is paying, which grant holds the record, and how to
 * stamp a write so the ordering rules accept it.
 */
trait ReadsPaidRail
{
    use ReadsBillableAttributes;

    /**
     * The paid rail granting the billable now, or null when none is.
     *
     * Two sources, because the record alone can lie in the direction that
     * costs a payer: a checkout over a comp is dropped by the write rules and
     * leaves the record naming nobody while Cashier bills the card.
     */
    protected function paidRail(Model $billable): ?BillingProvider
    {
        $provider = BillingProvider::fromWire($this->stringAttribute($billable, 'plan_provider'));

        if ($provider->isPaid()
            && PlanStatus::fromWire($this->stringAttribute($billable, 'plan_status'))->grants()
        ) {
            return $provider;
        }

        return $this->localStripeSubscriptionGrants($billable) ? BillingProvider::STRIPE : null;
    }

    /**
     * Whether the billable's local `default` Cashier subscription grants and
     * has not ended. A cancelled subscription still inside its period grants.
     */
    protected function localStripeSubscriptionGrants(Model $billable): bool
    {
        $subscription = StripeBillingState::defaultSubscription($billable);

        if ($subscription === null) {
            return false;
        }

        if (! StripeSubscriptionState::grants((string) $this->stringAttribute($subscription, 'stripe_status'))) {
            return false;
        }

        $endsAt = $this->dateAttribute($subscription, 'ends_at');

        return $endsAt === null || $endsAt->isFuture();
    }

    /**
     * Whether a plan may be given: a tier of the published ranking, or, where
     * no ranking is published, any non-empty id. An unpublished catalogue is a
     * fresh install's normal state, and the write rules still refuse a grant
     * that would take a held tier away there.
     */
    protected function isGrantablePlan(string $plan): bool
    {
        $tierOrder = BillingCatalogue::tierOrder();

        if ($tierOrder === []) {
            return trim($plan) !== '';
        }

        return in_array($plan, $tierOrder, true);
    }

    /**
     * Whether the record is a store's paused plan. It grants nothing for now,
     * but it has not ended, and a `manual` write over it would open the web
     * checkout beside a subscription that resumes.
     */
    protected function holdsPausedStorePlan(Model $billable): bool
    {
        return BillingProvider::fromWire($this->stringAttribute($billable, 'plan_provider'))->isStore()
            && PlanStatus::fromWire($this->stringAttribute($billable, 'plan_status')) === PlanStatus::PAUSED;
    }

    /**
     * Whether the record holds a paid tier that neither a grant row nor plan
     * time put there: a plan the application wrote itself, which plan time has
     * to leave alone.
     */
    protected function holdsForeignPlan(Model $billable): bool
    {
        $productId = (string) $this->stringAttribute($billable, 'plan_product_id');

        return ! BillingPlanTime::ownsProductId($productId)
            && ! str_starts_with($productId, 'grant:')
            && $this->holdsPaidTier(
                $this->stringAttribute($billable, 'plan'),
                $this->effectivePlanStatus($billable),
            );
    }

    /**
     * The open grant the billable's record is on, or null.
     */
    protected function grantOnRecord(Model $billable): ?BillingGrant
    {
        return BillingGrant::forBillable($billable)
            ->open()
            ->get()
            ->first(fn (BillingGrant $grant): bool => $this->isOnGrant($billable, $grant));
    }

    /**
     * Whether the record is MANUAL and names this grant.
     */
    protected function isOnGrant(Model $billable, BillingGrant $grant): bool
    {
        return BillingProvider::fromWire($this->stringAttribute($billable, 'plan_provider')) === BillingProvider::MANUAL
            && $this->stringAttribute($billable, 'plan_product_id') === $grant->productId();
    }

    /**
     * The stamp of a write on `$provider`: now, or one second past the record
     * when the record is already that rail's and `now()` is not later, so rule
     * 1 and rule 1b see a strictly newer event. A cross-rail write is never
     * compared by time, so it keeps `now()`.
     */
    protected function eventAtAfterRecord(Model $billable, BillingProvider $provider): CarbonInterface
    {
        $now = CarbonImmutable::now();
        $stored = $this->storedEventAt($billable);

        if ($stored === null
            || BillingProvider::fromWire($this->stringAttribute($billable, 'plan_provider')) !== $provider
        ) {
            return $now;
        }

        $next = CarbonImmutable::instance($stored)->addSecond();

        return $next->greaterThan($now) ? $next : $now;
    }

    /**
     * The billable's row, re-read under `lockForUpdate()`.
     */
    protected function lockedCopy(Model $billable): Model
    {
        return $billable->newQuery()->whereKey($billable->getKey())->lockForUpdate()->firstOrFail();
    }
}
