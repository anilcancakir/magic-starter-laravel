<?php

namespace AnilcanCakir\MagicStarter\Events\Billing;

use AnilcanCakir\MagicStarter\Enums\BillingProvider;
use AnilcanCakir\MagicStarter\Enums\PlanStatus;

/**
 * Fires when a subscriber's entitlement changed in a way a reader would notice, from a webhook or the reconciler.
 *
 * {@see self::startsPaying()} and {@see self::startsTrial()} read the conversion edges off the recorded before and
 * after snapshots, so a host counting conversions or rewarding a first payment does not re-derive them.
 */
final class EntitlementApplied extends BillingOutcomeEvent
{
    /**
     * The statuses of a subscription that is already running, so ACTIVE after one of them is no start.
     */
    private const RUNNING = [
        PlanStatus::ACTIVE,
        PlanStatus::PAST_DUE,
        PlanStatus::GRACE,
        PlanStatus::PAUSED,
    ];

    /**
     * Whether this apply is a subscriber starting to pay: ACTIVE on a paid rail (the card or a store) after a state
     * that was not already a running paid subscription.
     *
     * An operator's grant is never a start, since nobody paid. The first payment after a grant is one, whether the
     * grant was still open or had ended: `cross_rail` is set whenever the stored provider can grant, `MANUAL`
     * included, so only a paid rail that still granted makes it a subscriber moving rails. A row whose stored state
     * could not be read (a null `before`) claims no edge.
     */
    public function startsPaying(): bool
    {
        [$before, $beforeProvider, $after, $afterProvider] = $this->edge();

        if ($before === null || $after !== PlanStatus::ACTIVE || ! $afterProvider->isPaid()) {
            return false;
        }

        if ($this->movesBetweenPaidRails($before, $beforeProvider)) {
            return false;
        }

        return $beforeProvider === BillingProvider::MANUAL || ! in_array($before, self::RUNNING, true);
    }

    /**
     * Whether this apply starts a trial on a paid rail: TRIALING after any other state, and not a trialing
     * subscriber moving from one paid rail to another.
     */
    public function startsTrial(): bool
    {
        [$before, $beforeProvider, $after, $afterProvider] = $this->edge();

        if ($before === null || $after !== PlanStatus::TRIALING || ! $afterProvider->isPaid()) {
            return false;
        }

        return $before !== PlanStatus::TRIALING && ! $this->movesBetweenPaidRails($before, $beforeProvider);
    }

    /**
     * The stored status and provider before the apply and the written ones after it; a null first entry when the
     * stored row could not be read.
     *
     * @return array{0: ?PlanStatus, 1: BillingProvider, 2: PlanStatus, 3: BillingProvider}
     */
    private function edge(): array
    {
        $properties = $this->billingEvent->properties ?? [];
        $before = $properties['before'] ?? null;
        $after = is_array($properties['after'] ?? null) ? $properties['after'] : [];

        return [
            is_array($before) ? PlanStatus::fromWire($before['plan_status'] ?? null) : null,
            BillingProvider::fromWire(is_array($before) ? ($before['plan_provider'] ?? null) : null),
            PlanStatus::fromWire($after['plan_status'] ?? null),
            BillingProvider::fromWire($after['plan_provider'] ?? null),
        ];
    }

    private function movesBetweenPaidRails(PlanStatus $before, BillingProvider $beforeProvider): bool
    {
        return ($this->billingEvent->properties['cross_rail'] ?? false) === true
            && $beforeProvider->isPaid()
            && $before->grants();
    }
}
