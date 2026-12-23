<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use AnilcanCakir\MagicStarter\Jobs\SyncRevenueCatEntitlement;
use AnilcanCakir\MagicStarter\Support\StoreTransaction;

/**
 * Contract for keeping a row per store purchase, and for learning of its
 * refund.
 *
 * {@see WritesEntitlement} says what a billable may use now. This one says what
 * was bought: one App Store or Google Play transaction at a time, with its id
 * and its price. The package default discards it, so an application that wants
 * a purchase history, a credit balance or a revenue figure binds its own
 * implementation and owns the table behind it.
 *
 * ## What an implementation may rely on
 *
 *  - AT LEAST ONCE, never exactly once. A delivery can come twice, its job is
 *    retried, and every reconcile sweep hands over the same one-off purchases
 *    again. `provider` plus `transactionId` names one transaction for good, so
 *    put a unique index on the pair and write with an upsert.
 *  - NO ORDER. A refund carries the transaction id of the purchase it returns
 *    and can arrive BEFORE it, so a refund of an unknown transaction creates
 *    the row, and a purchase that arrives afterwards must not clear the refund
 *    time.
 *  - A NULL PRICE OR QUANTITY MEANS UNKNOWN and never overwrites a known one:
 *    RevenueCat can leave the price out of a delivery and of a sweep's read,
 *    and names a quantity in few deliveries and no sweep. On a refund the price
 *    is the amount given back, which need not be the amount paid.
 *  - THE FIRST BILLABLE STAYS. After RevenueCat transfers a purchase to another
 *    subscriber, the sweep names the new one for a transaction already on
 *    record. Moving the row is the application's decision; granting what it
 *    bought a second time is the mistake to avoid.
 *  - A THROW IS RETRIED. The entitlement is already written when this is called
 *    and the job runs again, so let a failure propagate instead of catching it.
 *    In a sweep the failure is reported, what the call wrote is rolled back and
 *    the next sweep is the retry, for as long as the billable stays on the
 *    store rail.
 *
 * ## Which RevenueCat events are recorded
 *
 *  - `INITIAL_PURCHASE`, `RENEWAL` and `NON_RENEWING_PURCHASE`: a purchase.
 *  - `PRODUCT_CHANGE`: NOT recorded, whatever price it carries. It announces a
 *    change under the transaction id of the period being left, and the charge
 *    arrives as its own `RENEWAL` or `INITIAL_PURCHASE`.
 *  - `CANCELLATION`: a refund when `cancel_reason` is `CUSTOMER_SUPPORT` or the
 *    price is negative, which RevenueCat documents for refunds only. Any other
 *    cancellation is auto-renew switched off and moves no money.
 *  - `REFUND_REVERSED`: NOT recorded. A refund time on record stays.
 *  - `UNCANCELLATION`, `BILLING_ISSUE`, `SUBSCRIPTION_PAUSED`, `EXPIRATION`,
 *    `SUBSCRIPTION_EXTENDED` and `TRANSFER`: no money moved, not recorded.
 *
 * A free trial, a purchase at price zero and a purchase shared by a family
 * member are not recorded either: this billable paid nothing. The first paid
 * period after a trial arrives as a `RENEWAL` and is.
 *
 * ## What never arrives here
 *
 *  - The refund of an EARLIER subscription period: RevenueCat reports a refund
 *    only when the latest period is the one refunded.
 *  - Anything saying that a swept one-off purchase was shared by a family
 *    member. RevenueCat's subscriber read does not mark it, so the sweep hands
 *    it over like a paid one.
 *
 * @see SyncRevenueCatEntitlement the caller, for deliveries and sweeps alike
 */
interface RecordsStoreTransaction
{
    /**
     * Record one purchase, or the refund of one.
     *
     * The billable is resolved exactly as the entitlement's is, and a sandbox
     * transaction arrives only where the sandbox configuration accepts it for
     * this billable, marked as sandbox.
     */
    public function record(StoreTransaction $transaction): void;
}
