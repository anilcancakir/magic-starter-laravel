<?php

namespace AnilcanCakir\MagicStarter\Traits;

use AnilcanCakir\MagicStarter\Enums\BillingEventType;
use AnilcanCakir\MagicStarter\Enums\BillingProvider;
use AnilcanCakir\MagicStarter\Enums\PlanStatus;
use AnilcanCakir\MagicStarter\Models\BillingEvent;
use AnilcanCakir\MagicStarter\Support\BillingCatalogue;
use AnilcanCakir\MagicStarter\Support\ReadsBillableAttributes;
use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;

/**
 * Cashier-style reads on the billable model that answer for every rail.
 *
 * Cashier's `subscribed()` answers for Stripe alone: a customer who bought on
 * the App Store or the Play Store, or was granted a plan by an operator, has no
 * Cashier row and reads as not subscribed. These methods read the provenance
 * columns this package writes for every rail instead, so a store buyer is
 * entitled exactly like a card buyer and the application never has to ask which
 * rail sold the plan before it decides what to show.
 *
 * Opt-in, and read only: nothing here writes a column. A tier is "held" only
 * while the plan is entitled; a finished or paused plan reads as the free floor
 * even if the tier is still stored, so a gate on {@see self::tierAtLeast()}
 * cannot be passed by a lapsed customer.
 *
 * Every read goes through {@see ReadsBillableAttributes}, so a model that casts
 * `plan` to an enum of its own answers the same as one that casts nothing.
 */
trait HasEntitlement
{
    use ReadsBillableAttributes;

    /**
     * Whether somebody is paying for a tier above the free floor right now.
     *
     * Dunning statuses count, since the plan is still owed to the customer while
     * the rail retries the charge. The rail is not consulted: an operator grant
     * entitles like a card.
     */
    public function entitled(): bool
    {
        return $this->holdsPaidTier(
            $this->stringAttribute($this, 'plan'),
            $this->effectivePlanStatus($this),
        );
    }

    /**
     * The last moment the billable lost its plan; null while entitled and when it never had one.
     *
     * Where the package knows the real end, that is the answer:
     *
     * - What the rail said when the loss was reported: Stripe's `ended_at`, or the expiry or
     *   grace end of the store subscription. A grant revoked by staff ended at the revoke.
     * - Else a period that ran out (an `active` or `trialing` one that was over when the loss was
     *   reported) ended at its end, not when a webhook or a sweep reported it. A grant past its
     *   expiry that a sweep ended is such a period.
     * - A local trial or earned time that ran out ended when it ran out, also before anything has
     *   written a row for it.
     *
     * Otherwise it is the time of the `billing_events` row that reported the loss: a cancellation
     * or pause inside a period with no date from the rail, or a dunning window (`past_due`,
     * `grace`) that closed with none, whose period end may not be the day access stopped.
     *
     * That history is pruned after `magic-starter.billing.events_retention_days` (kept forever
     * by default), and an end whose row is gone reads as null. So does an end nothing recorded,
     * such as columns the application cleared itself. Costs one query at most.
     *
     * @throws QueryException When the `billing_events` table is not migrated.
     * @throws InvalidFormatException When a stored end date is not a date.
     */
    public function entitlementEndedAt(): ?CarbonInterface
    {
        // 1. Nothing has ended while the plan is held.
        if ($this->entitled()) {
            return null;
        }

        // 2. Still a paid tier on a granting status, yet not entitled: plan time that ran out and
        //    that no job has closed. The record holds its end.
        $stored = PlanStatus::fromWire($this->stringAttribute($this, 'plan_status'));

        if ($this->holdsPaidTier($this->stringAttribute($this, 'plan'), $stored)) {
            return $this->dateAttribute($this, 'plan_current_period_end');
        }

        // 3. The newest row with a paid plan on either side. A later change between two states
        //    without one moves nothing.
        $event = BillingEvent::query()
            ->where('type', BillingEventType::ENTITLEMENT_APPLIED->value)
            ->where('billable_type', $this->getMorphClass())
            ->where('billable_id', (string) $this->getKey())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursor()
            ->first(fn (BillingEvent $event): bool => $this->snapshotHeldPlan($event, 'before')
                || $this->snapshotHeldPlan($event, 'after'));

        // 4. A newest row that left a plan means the loss after it is on no row.
        if ($event === null || $this->snapshotHeldPlan($event, 'after')) {
            return null;
        }

        // 5. The end the rail named, else that of a running period. Never later than the report.
        $before = $event->properties['before'];
        $running = in_array($before['plan_status'], [PlanStatus::ACTIVE->value, PlanStatus::TRIALING->value], true);
        $known = $event->properties['ended_at'] ?? ($running ? $before['plan_current_period_end'] : null);
        $end = $known === null ? null : Carbon::parse($known)->setTimezone($event->created_at->getTimezone());

        return $end?->lessThan($event->created_at) ? $end : $event->created_at;
    }

    /**
     * Whether the tier the customer currently holds is exactly [$tier].
     *
     * A lapsed customer holds the floor, so `onTier('pro')` is false for a
     * cancelled pro plan and `onTier(<floor>)` is true.
     */
    public function onTier(string $tier): bool
    {
        return $this->entitlementTier() === $tier;
    }

    /**
     * Whether the held tier ranks at or above [$tier] in `billing.tier_order`.
     *
     * A tier outside the ranking, on either side, answers false: an unranked
     * word cannot be compared, and guessing would let a gate open by accident.
     */
    public function tierAtLeast(string $tier): bool
    {
        $order = BillingCatalogue::tierOrder();

        $wanted = array_search($tier, $order, true);
        $held = array_search($this->entitlementTier(), $order, true);

        return $wanted !== false && $held !== false && $held >= $wanted;
    }

    /**
     * Whether the plan is inside a grace window that has not closed yet.
     *
     * @throws InvalidFormatException When the stored end date is not a date.
     */
    public function onGracePeriod(): bool
    {
        return $this->dateAttribute($this, 'plan_grace_period_ends_at')?->isFuture() ?? false;
    }

    /**
     * The rail behind the stored plan; `NONE` when none ever charged it.
     */
    public function entitlementProvider(): BillingProvider
    {
        return BillingProvider::fromWire($this->stringAttribute($this, 'plan_provider'));
    }

    /**
     * The catalogue key of the product the entitlement was bought as.
     *
     * Null when the plan is not entitled, when no product id was recorded, or
     * when the recorded id matches no catalogue product (a config gap, never a
     * guess). The id is a Stripe price id or a store product id, resolved in
     * the order the `billing` wire uses, so both name the same key.
     */
    public function entitledProduct(): ?string
    {
        if (! $this->entitled()) {
            return null;
        }

        return BillingCatalogue::productForRailId($this->stringAttribute($this, 'plan_product_id'))['key'] ?? null;
    }

    /**
     * The tier the customer holds right now: the stored one while entitled,
     * otherwise the floor, the first entry of `billing.tier_order`.
     *
     * A finished or paused plan answers the floor even while its tier is still
     * stored, so this can differ from the `plan` the billing endpoint sends,
     * which is the raw column. A tier outside the ranking is answered as
     * stored. Null only when nothing grants and no ranking is published, which
     * the billing feature refuses to boot with.
     *
     * Named for the concern because a model using this trait may already have
     * methods of its own, and a clash here would silently replace the rule.
     */
    public function entitlementTier(): ?string
    {
        return $this->entitled() ? $this->stringAttribute($this, 'plan') : BillingCatalogue::floor();
    }

    /**
     * Whether one side of an `entitlement_applied` row held a paid plan. A `before` that could
     * not be read at the time of the write counts as none.
     */
    private function snapshotHeldPlan(BillingEvent $event, string $side): bool
    {
        $snapshot = $event->properties[$side] ?? null;

        return $snapshot !== null
            && $this->holdsPaidTier($snapshot['plan'], PlanStatus::fromWire($snapshot['plan_status']));
    }
}
