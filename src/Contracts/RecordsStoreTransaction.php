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
 *  - A NULL PRICE MEANS UNKNOWN and never overwrites a known one: the sweep has
 *    no price, and it can run before or after the webhook. On a refund the
 *    price is the amount given back, which need not be the amount paid.
 *  - THE FIRST BILLABLE STAYS. After RevenueCat transfers a purchase to another
 *    subscriber, the sweep names the new one for a transaction already on
 *    record. Moving the row is the application's decision; granting what it
 *    bought a second time is the mistake to avoid.
 *  - A THROW IS RETRIED. The entitlement is already written when this is called
 *    and the job runs again, so let a failure propagate instead of catching it.
 *    In a sweep the failure is reported and the next sweep is the retry.
 *
 * ## Which RevenueCat events are recorded
 *
 *  - `INITIAL_PURCHASE`, `RENEWAL` and `NON_RENEWING_PURCHASE`: a purchase.
 *  - `PRODUCT_CHANGE`: a purchase of the new product, only when the event
 *    carries a price above zero. RevenueCat normally announces the change at
 *    zero and sends the charge as its own `RENEWAL` or `INITIAL_PURCHASE`.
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
