<?php

namespace AnilcanCakir\MagicStarter\Jobs;

use AnilcanCakir\MagicStarter\Actions\DiscardStoreTransaction;
use AnilcanCakir\MagicStarter\Contracts\RecordsStoreTransaction;
use AnilcanCakir\MagicStarter\Contracts\WritesEntitlement;
use AnilcanCakir\MagicStarter\Enums\BillingChannel;
use AnilcanCakir\MagicStarter\Enums\BillingEventType;
use AnilcanCakir\MagicStarter\Enums\BillingProvider;
use AnilcanCakir\MagicStarter\Enums\BillingSaleKind;
use AnilcanCakir\MagicStarter\Enums\BillingSource;
use AnilcanCakir\MagicStarter\Enums\PlanStatus;
use AnilcanCakir\MagicStarter\Enums\ProductType;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Models\BillingPlanTime;
use AnilcanCakir\MagicStarter\Models\ProcessedWebhookEvent;
use AnilcanCakir\MagicStarter\Support\BillingCatalogue;
use AnilcanCakir\MagicStarter\Support\BillingEventRecorder;
use AnilcanCakir\MagicStarter\Support\BillingLog;
use AnilcanCakir\MagicStarter\Support\Currency;
use AnilcanCakir\MagicStarter\Support\EntitlementWrite;
use AnilcanCakir\MagicStarter\Support\ReadsBillableAttributes;
use AnilcanCakir\MagicStarter\Support\RevenueCatClient;
use AnilcanCakir\MagicStarter\Support\SalesRecorder;
use AnilcanCakir\MagicStarter\Support\SoftDeletingTeams;
use AnilcanCakir\MagicStarter\Support\StoreTransaction;
use AnilcanCakir\MagicStarter\Support\TeamKey;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Foundation\Queue\Queueable as FoundationQueueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * The store rail's feeder for the billable's entitlement columns.
 *
 * A RevenueCat webhook is a dirty signal, not a source. The event says
 * something about a subscriber changed; WHAT they are now entitled to is read
 * back from `GET /v1/subscribers/{app_user_id}` ({@see RevenueCatClient}) and
 * claimed through {@see WritesEntitlement}, which is the only code path allowed
 * to write those columns.
 *
 * ## The event type does not decide the tier. That is the whole design.
 *
 * Six of the event types that reach this job can change an entitlement, and
 * four of them mean the opposite of what their name suggests:
 *
 *  - `CANCELLATION` is auto-renew switched off. The customer has paid through
 *    the end of the period and is still entitled. It does NOT revoke.
 *  - `BILLING_ISSUE` is a charge that failed and a store that is retrying, with
 *    a grace window attached. It does NOT revoke.
 *  - `SUBSCRIPTION_PAUSED` (Google Play only) carries a resume date, and the
 *    pause takes effect at the end of the paid period. It does NOT revoke.
 *  - `PRODUCT_CHANGE` announces a change that is NOT yet in effect; the new
 *    product starts at the next renewal, which arrives later as its own
 *    `RENEWAL`. Writing its tier downgrades somebody who has not been
 *    downgraded.
 *
 * Rather than four exceptions, there is one rule: no entitlement claim reads a
 * tier, a product id or a period out of the event. It reads WHICH subscribers to
 * re-read (and when the event happened, for ordering), then maps everything else
 * from the authoritative response. `EXPIRATION` revokes not because of its name
 * but because by the time it is delivered the authoritative read shows nothing
 * live.
 *
 * ## Every ambiguity resolves toward keeping the entitlement
 *
 * A tier held a little too long costs a log line; a tier taken from somebody who
 * is paying costs a support ticket and their trust. So: an unmapped product
 * warns and writes nothing (the same rule the Stripe feeder applies to an
 * unmapped price); a subscriber whose only subscriptions are sandbox purchases
 * writes nothing; a subscription whose dates cannot be read writes nothing; a
 * failed read raises so the queue retries instead of revoking. Only an
 * authoritative read that shows nothing live revokes, and then only on the store
 * rail that granted it.
 *
 * ## The purchase itself is read from the event, and handed over last
 *
 * What was bought is the opposite case: the event is the only place that carries
 * the price, and a transaction does not change once it has happened. So the job
 * also hands the event's transaction to {@see RecordsStoreTransaction}
 * ({@see self::recordEventTransaction()}), whose doc block lists the event types.
 *
 * The call comes AFTER the entitlement write and its failure propagates. The
 * write has landed by then, so a broken purchase table costs nobody a tier, and
 * the throw makes the queue run the whole job again: the read and the claim
 * repeat harmlessly (an equal timestamp that takes nothing away re-applies) and
 * the recorder gets the transaction again. Before the write, or caught here, one
 * of the two would be lost. When every attempt fails, {@see self::failed()}
 * releases the event id and the job stays in `failed_jobs`, where
 * `queue:retry` still carries the event.
 *
 * On the `sync` queue the webhook runs this job inside its own transaction, so
 * there a throw rolls back the claim and the write together and answers 500,
 * and RevenueCat's redelivery is the retry.
 *
 * ## Idempotency is not this job's problem
 *
 * It needs none of its own. RevenueCat reuses the `id` and the
 * `event_timestamp_ms` on every retry, the webhook endpoint dedupes on the id,
 * and the write action drops any claim whose event is not strictly newer than
 * the one already on record for the same rail. A second mechanism here would
 * only be a second thing to get wrong.
 *
 * What this job DOES own is releasing that claim when it dies permanently
 * ({@see self::failed()}). That is not a second dedup mechanism; it is the one
 * thing the endpoint cannot do, because it commits the claim minutes before the
 * work is attempted and its own retry budget is spent long before RevenueCat
 * stops redelivering.
 */
class SyncRevenueCatEntitlement implements ShouldQueue
{
    use FoundationQueueable;
    use InteractsWithQueue;
    use Queueable;

    /**
     * The provenance column this job reads back is decoded through the shared
     * readers rather than off the model. The package ships the columns and not
     * the model that casts them, so an adopter is free to cast `plan_provider`
     * to a tier enum of their own; read straight off the model that value is an
     * enum instance where `BillingProvider::fromWire()` wants a `?string`, which
     * is a TypeError on a revocation path.
     */
    use ReadsBillableAttributes;

    use SerializesModels;

    /**
     * The queue this job rides.
     *
     * `default`, because it is the one queue an adopter's worker drains without
     * being told to. A package-owned `billing` queue would need a supervisor
     * entry in the same breath, on infrastructure this package does not own, and
     * a queue with no worker behind it is a job that dispatches successfully and
     * never runs.
     */
    public const QUEUE = 'default';

    /**
     * The namespace the store rail's event ids are claimed under.
     *
     * `ProcessedWebhookEvent.event_id` is ONE unique column serving two senders
     * whose id spaces are unrelated, and the prefix is what keeps a Stripe id
     * from turning a real store delivery into a permanent no-op.
     *
     * PUBLIC, unlike the application this was extracted from, where it was
     * `protected` and the webhook controller spelled the same prefix inline: the
     * two could drift, and the only thing keeping them together was an
     * end-to-end test that claimed through the endpoint. Here the controller
     * that claims the id ships in the same package, so it can name this constant
     * instead of a second copy of the string, and the drift stops being possible
     * rather than being watched for. The dependency direction is the safe one: a
     * controller may know its job, a job must not know its controller.
     */
    public const CLAIM_PREFIX = 'rc:';

    /**
     * How many days after its expiry a store may still charge a subscription
     * whose renewal failed: Apple's billing retry period, and Google Play's
     * account hold together with its grace period.
     */
    protected const BILLING_RETRY_DAYS = 60;

    /**
     * How many hours after its expiry a subscription with neither a
     * cancellation nor a failed charge on record is taken for a renewal
     * RevenueCat has not reported yet.
     */
    protected const RENEWAL_REPORT_HOURS = 24;

    /**
     * How long one billable's lock is held at most, above the job's own timeout, so that a worker that died
     * cannot keep it.
     */
    protected const LOCK_SECONDS = 60;

    /**
     * How long a run waits for another run of the same billable before it gives up, above the client's read
     * timeout.
     */
    protected const LOCK_WAIT_SECONDS = 15;

    /**
     * The refusals that leave a `delivery_refused` row, as an allow-list rather
     * than a deny-list: a reason added later stays log-only until somebody
     * decides it deserves history, because a wrong inclusion writes a row on
     * every delivery that reaches it.
     *
     * Left out on purpose: `family_shared_entitlement` (the tier WAS granted, so
     * it is an operator note and not a refusal), `unfed_store` (another rail's
     * subscription, ignored by design) and `released_burnt_event_id`, which is
     * recorded by {@see self::failed()} under its own gate.
     *
     * @var list<string>
     */
    protected const RECORDED_REFUSALS = [
        'malformed_app_user_id',
        'unknown_billable',
        'ambiguous_aliases',
        'sandbox_only_subscriber',
        'undated_subscriptions',
        'unmapped_product',
        'nothing_to_revoke',
    ];

    /**
     * RevenueCat abandons a delivery after five attempts inside about three
     * hours, so a read that fails transiently must be retried here rather than
     * left to the reconciler: the alternative is a paying customer on the free
     * tier until the next sweep.
     *
     * @var int
     */
    public $tries = 3;

    /**
     * Comfortably above the operation budget of the reads it makes
     * ({@see RevenueCatClient}: 10 seconds each), and under the 60 seconds a
     * queue worker is given by default. A `TRANSFER` re-reads both sides, so the
     * arithmetic has to hold for a handful of reads rather than one.
     *
     * @var int
     */
    public $timeout = 55;

    /**
     * Which path dispatched this re-read, as the `billing_events` row of each
     * claim it makes will name it: a RevenueCat delivery, or the reconciler's
     * sweep running the same read on its own schedule.
     *
     * Declared here with its default and assigned in the constructor rather
     * than promoted, deliberately. A promoted parameter's default applies to
     * the PARAMETER only, and a queued job is rebuilt by unserialising rather
     * than by calling its constructor: a job serialised before this property
     * existed would come back with a promoted `$source` uninitialised and throw
     * on first read. A declared default is what unserialising leaves behind.
     */
    protected BillingSource $source = BillingSource::WEBHOOK;

    /**
     * @param  array<string, mixed>  $event  the RevenueCat webhook `event`
     *                                       object. For the ENTITLEMENT only
     *                                       identity and ordering are read from
     *                                       it: `app_user_id` plus
     *                                       `transferred_to`/`transferred_from`
     *                                       (which subscribers to re-read),
     *                                       `original_app_user_id` and `aliases`
     *                                       (a fallback when the last-seen id is
     *                                       not a billable key),
     *                                       `event_timestamp_ms` (the ordering
     *                                       key) and `type` (recorded verbatim
     *                                       as the rail's own word). Not the
     *                                       tier, not the product, not the
     *                                       period: those come only from the
     *                                       authoritative read. The PURCHASE is
     *                                       read from it as well; see
     *                                       {@see self::recordEventTransaction()}
     * @param  BillingSource  $source  who asked for the re-read; see
     *                                 {@see self::$source}
     */
    public function __construct(protected array $event, BillingSource $source = BillingSource::WEBHOOK)
    {
        $this->source = $source;

        $this->onQueue(self::QUEUE);
    }

    /**
     * Wait a minute, then five, before giving up. A store's API and our own
     * network are the failures being waited out here.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    /**
     * Re-read every subscriber this event touches and claim what each one is
     * owed, then hand over what was bought.
     */
    public function handle(RevenueCatClient $revenueCat, WritesEntitlement $writeEntitlement): void
    {
        // The alias fallback applies to the event's OWN subscriber and to nothing
        // else. `transferred_from` and `transferred_to` name two DIFFERENT
        // subscribers, and `aliases` describes one, so substituting an alias for
        // a transferred id would read one side's subscriber and claim it against
        // the other side's billable: an anonymous source id would resolve to the
        // destination billable and then claim that billable's entitlement from
        // the emptied source, which is a revocation against the subject that just
        // gained the subscription.
        $primary = is_string($this->event['app_user_id'] ?? null)
            ? trim((string) $this->event['app_user_id'])
            : null;

        $named = [];

        foreach ($this->appUserIds() as $appUserId) {
            $billable = $this->resolveBillable($appUserId, allowAliasFallback: $appUserId === $primary);

            if ($billable instanceof Model) {
                $named[] = [$billable, $appUserId];
            }
        }

        // Inside a transaction (the webhook's, on `sync`) a row stays locked until the last one is written, so two
        // deliveries naming the same two billables take them in one order. A failure there rolls both back. Outside
        // one each write commits alone, and the order of `appUserIds()` stands.
        if ($named !== [] && $named[0][0]->getConnection()->transactionLevel() > 0) {
            usort($named, fn (array $a, array $b): int => strcmp(self::lockKey($a[0]), self::lockKey($b[0])));
        }

        foreach ($named as [$billable, $appUserId]) {
            $subscriber = $this->syncSubscriber($billable, $appUserId, $revenueCat, $writeEntitlement);

            $this->recordTransactions($billable, $subscriber);
        }
    }

    /**
     * The cache lock under which one billable's subscriber is read and written.
     */
    public static function lockKey(Model $billable): string
    {
        return 'magic-starter:billing:store-sync:' . $billable->getMorphClass() . ':' . $billable->getKey();
    }

    /**
     * Read one subscriber and claim what it owes, one run at a time per billable, so that an older read never
     * lands after a newer one.
     *
     * The cache lock covers the read and the write. The write runs on the row re-read with `lockForUpdate()`,
     * and that row lock is what carries the order further: on the `sync` queue, or inside an operator's act,
     * the write commits after this method returns, and the next run waits on the row until it has.
     *
     * @return array<string, mixed> the RevenueCat `subscriber` object
     *
     * @throws RuntimeException When another run holds the billable for longer than the wait: no answer, so the
     *                          entitlement is left as it is and the caller retries, as for a failed read.
     */
    protected function syncSubscriber(
        Model $billable,
        string $appUserId,
        RevenueCatClient $revenueCat,
        WritesEntitlement $writeEntitlement,
    ): array {
        try {
            return Cache::lock(self::lockKey($billable), static::LOCK_SECONDS)->block(
                static::LOCK_WAIT_SECONDS,
                function () use ($billable, $appUserId, $revenueCat, $writeEntitlement): array {
                    $subscriber = $revenueCat->subscriber($appUserId);

                    $billable->getConnection()->transaction(
                        fn () => $this->claimOnLockedRow($billable, $subscriber, $writeEntitlement),
                    );

                    return $subscriber;
                },
            );
        } catch (LockTimeoutException $busy) {
            throw new RuntimeException('Another sync of this billable is still running.', previous: $busy);
        }
    }

    /**
     * @param  array<string, mixed>  $subscriber
     */
    protected function claimOnLockedRow(Model $billable, array $subscriber, WritesEntitlement $writeEntitlement): void
    {
        $fresh = $billable->newQueryWithoutScopes()->whereKey($billable->getKey())->lockForUpdate()->first();

        if (! $fresh instanceof Model || $this->holdsNothingToClaim($fresh, $subscriber)) {
            return;
        }

        $claim = $this->claimFor($fresh, $subscriber);

        if ($claim instanceof EntitlementWrite) {
            $writeEntitlement->write($claim);
        }
    }

    /**
     * Whether a sweep read a subscriber with no subscription for a billable no rail ever wrote, or whose record
     * is plan time's: there is nothing to grant or revoke, only perhaps one-off purchases to hand over.
     *
     * @param  array<string, mixed>  $subscriber
     */
    protected function holdsNothingToClaim(Model $billable, array $subscriber): bool
    {
        return $this->source === BillingSource::RECONCILE
            && ($subscriber['subscriptions'] ?? []) === []
            && (BillingProvider::fromWire($this->stringAttribute($billable, 'plan_provider')) === BillingProvider::NONE
                || $this->isOnPlanTime($billable));
    }

    /**
     * Whether the record is a local trial's or an earned month's, running or over.
     */
    protected function isOnPlanTime(Model $billable): bool
    {
        return BillingPlanTime::ownsProductId((string) $this->stringAttribute($billable, 'plan_product_id'));
    }

    /**
     * Hand over what this run knows was bought: the event's own transaction on
     * a delivery, the subscriber's one-off purchases on a sweep.
     *
     * An operator's re-read records nothing. It runs inside the operator's own
     * transaction, which a failed insert would abort on PostgreSQL.
     *
     * Both paths resolve the recorder only once they have a purchase to hand
     * over, so one that cannot be built fails no run that never needed it. It
     * is not injected into {@see self::handle()} for the reason
     * {@see self::warn()} gives.
     *
     * @param  array<string, mixed>  $subscriber
     */
    protected function recordTransactions(Model $billable, array $subscriber): void
    {
        if ($this->source === BillingSource::WEBHOOK) {
            $this->recordEventTransaction($billable);
        }

        if ($this->source === BillingSource::RECONCILE) {
            $this->recordOneOffPurchases($billable, $subscriber);
        }
    }

    /**
     * Record the purchase or the refund this delivery is about, when it is
     * about one. {@see RecordsStoreTransaction} lists the event types.
     *
     * With the sales record on, the same delivery also writes its row there,
     * a trial that started or an auto-renewal switched off included, which
     * move no money and never reach the application's recorder.
     */
    protected function recordEventTransaction(Model $billable): void
    {
        // 1. Only an event that moved this billable's own money, or one the
        //    record keeps without an amount.
        $isRefund = $this->isRefund();
        $keepsSales = Features::hasSalesRecordFeatures();
        $moneyless = $keepsSales ? $this->moneylessSaleKind() : null;

        if (! $isRefund && ! $this->isPaidPurchase() && $moneyless === null) {
            return;
        }

        if (($this->event['is_family_share'] ?? false) === true) {
            return;
        }

        // 2. The sandbox rule again, for THIS billable: the endpoint may have
        //    let the event in through somebody else's allowlisted alias.
        $sandbox = strtoupper(trim((string) $this->eventText('environment'))) !== 'PRODUCTION';

        if ($sandbox && ! $this->acceptsSandbox($billable)) {
            return;
        }

        // 3. Another rail's sale is not this feeder's to record.
        $store = $this->eventText('store');
        $provider = BillingProvider::fromRevenueCatStore($store);

        if ($store !== null && $provider === null) {
            return;
        }

        // 4. Nobody is listening, so an unreadable purchase is not worth a log
        //    line either.
        $recorder = $moneyless === null ? app(RecordsStoreTransaction::class) : null;

        if ($recorder instanceof DiscardStoreTransaction) {
            $recorder = null;
        }

        if ($recorder === null && ! $keepsSales) {
            return;
        }

        // 5. Without all of these the row could not be told from another one.
        $transactionId = $this->storeId($this->event['transaction_id'] ?? null);
        $productId = $this->eventText('product_id');
        $purchasedAt = $this->eventInstant('purchased_at_ms');

        if ($provider === null || $transactionId === null || $productId === null || $purchasedAt === null) {
            $this->log(
                'unrecordable_transaction',
                'A RevenueCat event about a purchase does not identify it; the purchase is not recorded.',
                [
                    'missing' => array_keys(array_filter([
                        'store' => $provider === null,
                        'transaction_id' => $transactionId === null,
                        'product_id' => $productId === null,
                        'purchased_at_ms' => $purchasedAt === null,
                    ])),
                ],
            );

            return;
        }

        if ($moneyless !== null) {
            app(SalesRecorder::class)->record(
                kind: $moneyless,
                billable: $billable,
                provider: $provider,
                transactionId: $transactionId,
                occurredAt: $moneyless === BillingSaleKind::TRIAL_STARTED ? $purchasedAt : $this->eventAt(),
                sandbox: $sandbox,
                productId: $productId,
                eventId: $this->deliveryId(),
            );

            return;
        }

        // Never the dollar `price`: `currency` does not describe it.
        [$priceMinor, $currency] = $this->minorPrice(
            $this->event['price_in_purchased_currency'] ?? null,
            $this->event['currency'] ?? null,
        );
        $quantity = $this->event['quantity'] ?? null;

        $transaction = new StoreTransaction(
            billable: $billable,
            provider: $provider,
            type: $this->productType($productId, $this->isOneOffEvent()),
            transactionId: $transactionId,
            originalTransactionId: $this->storeId($this->event['original_transaction_id'] ?? null),
            productId: $productId,
            priceMinor: $priceMinor,
            currency: $currency,
            sandbox: $sandbox,
            purchasedAt: $purchasedAt,
            refundedAt: $isRefund ? $this->eventAt() : null,
            eventId: $this->deliveryId(),
            quantity: is_int($quantity) && $quantity > 0 ? $quantity : null,
            taxShare: $this->number($this->event['tax_percentage'] ?? null),
            commissionShare: $this->number($this->event['commission_percentage'] ?? null),
            trialConversion: ($this->event['is_trial_conversion'] ?? false) === true,
        );

        // The application's recorder first, as it is called without the record. Its failure still fails the
        // job, but costs the record no row: a refund or renewal dropped here is one no sweep can rebuild.
        try {
            $recorder?->record($transaction);
        } finally {
            if ($keepsSales) {
                $this->keepSale($this->saleKind($transaction), $transaction);
            }
        }
    }

    /**
     * The kind of a delivery that changes what a subscriber will pay without
     * moving money now, or null for any other.
     *
     * Only a switch-off the subscriber chose counts: RevenueCat sends the same
     * `CANCELLATION` for a failed charge, a declined price increase and a
     * developer's own cancel.
     */
    protected function moneylessSaleKind(): ?BillingSaleKind
    {
        if ($this->eventType() === 'INITIAL_PURCHASE' && $this->eventText('period_type') === 'TRIAL') {
            return BillingSaleKind::TRIAL_STARTED;
        }

        $reason = $this->eventText('cancel_reason');

        return $this->eventType() === 'CANCELLATION'
            && ! $this->isRefund()
            && ($reason === 'UNSUBSCRIBE' || $reason === 'COMMITMENT_UNSUBSCRIBE')
            ? BillingSaleKind::AUTO_RENEW_OFF
            : null;
    }

    /**
     * The kind of the purchase or refund this delivery hands over.
     */
    protected function saleKind(StoreTransaction $transaction): BillingSaleKind
    {
        return match (true) {
            $transaction->isRefund() => BillingSaleKind::REFUND,
            $transaction->trialConversion => BillingSaleKind::TRIAL_CONVERTED,
            $this->eventType() === 'INITIAL_PURCHASE' => BillingSaleKind::FIRST_PURCHASE,
            $this->eventType() === 'RENEWAL' => BillingSaleKind::RENEWAL,
            default => BillingSaleKind::ONE_OFF_PURCHASE,
        };
    }

    protected function keepSale(BillingSaleKind $kind, StoreTransaction $transaction): void
    {
        app(SalesRecorder::class)->record(
            kind: $kind,
            billable: $transaction->billable,
            provider: $transaction->provider,
            transactionId: $transaction->transactionId,
            occurredAt: $transaction->refundedAt ?? $transaction->purchasedAt,
            sandbox: $transaction->sandbox,
            productId: $transaction->productId,
            grossMinor: $transaction->priceMinor,
            currency: $transaction->currency,
            taxShare: $transaction->taxShare,
            commissionShare: $transaction->commissionShare,
            eventId: $transaction->eventId,
        );
    }

    /**
     * Hand over every one-off purchase the subscriber holds, for the ones whose
     * webhook never arrived.
     *
     * All of them on every sweep, because nothing here can ask the recorder
     * what it already has. The read carries no sign of a refund or of family
     * sharing, and it holds only the latest period of a subscription, so past
     * renewals cannot be rebuilt from it and are not attempted.
     *
     * A failing recorder is reported and the walk goes on, whether it cannot be
     * built or cannot record: the next sweep hands the same purchase over again,
     * and a throw would reach the reconciler as an unreadable rail, which it was
     * not.
     *
     * @param  array<string, mixed>  $subscriber
     */
    protected function recordOneOffPurchases(Model $billable, array $subscriber): void
    {
        $acceptsSandbox = $this->acceptsSandbox($billable);
        $transactions = [];
        $unidentified = 0;

        // 1. Read the purchases that count.
        foreach ((array) ($subscriber['non_subscriptions'] ?? []) as $productId => $purchases) {
            foreach (array_filter((array) $purchases, 'is_array') as $purchase) {
                $provider = BillingProvider::fromRevenueCatStore($purchase['store'] ?? null);
                $sandbox = $this->isSandbox($purchase);
                $price = is_array($purchase['price'] ?? null) ? $purchase['price'] : [];
                $amount = $this->number($price['amount'] ?? null);

                if ($provider === null || ($sandbox && ! $acceptsSandbox) || ($amount !== null && $amount <= 0)) {
                    continue;
                }

                // Never the entry's `id`: that one is RevenueCat's own, and the
                // webhook names the same purchase by the store's.
                $transactionId = $this->storeId($purchase['store_transaction_id'] ?? null);
                $purchasedAt = $this->instant($purchase['purchase_date'] ?? null);

                if ($transactionId === null || $purchasedAt === null) {
                    $unidentified++;

                    continue;
                }

                [$priceMinor, $currency] = $this->minorPrice($amount, $price['currency'] ?? null);

                $transactions[] = new StoreTransaction(
                    billable: $billable,
                    provider: $provider,
                    type: $this->productType((string) $productId, isOneOff: true),
                    transactionId: $transactionId,
                    originalTransactionId: null,
                    productId: (string) $productId,
                    priceMinor: $priceMinor,
                    currency: $currency,
                    sandbox: $sandbox,
                    purchasedAt: $purchasedAt,
                );
            }
        }

        if ($transactions === [] && $unidentified === 0) {
            return;
        }

        // 2. Hand them over, unless nobody is listening.
        $keepsSales = Features::hasSalesRecordFeatures();
        $recorder = null;

        try {
            $recorder = app(RecordsStoreTransaction::class);
        } catch (Throwable $failure) {
            $this->reportUnrecorded($billable, $failure);
        }

        if ($recorder instanceof DiscardStoreTransaction) {
            $recorder = null;
        }

        if ($recorder === null && ! $keepsSales) {
            return;
        }

        foreach ($transactions as $transaction) {
            // A caller may hold a transaction, the admin panel's own among
            // them: PostgreSQL then refuses everything after a failed
            // statement, unless a savepoint takes it back. The two writes fail
            // apart, so neither costs the other its row.
            if ($recorder !== null) {
                try {
                    DB::transaction(fn () => $recorder->record($transaction));
                } catch (Throwable $failure) {
                    $this->reportUnrecorded($billable, $failure);
                }
            }

            if ($keepsSales) {
                try {
                    DB::transaction(fn () => $this->keepSale(BillingSaleKind::ONE_OFF_PURCHASE, $transaction));
                } catch (Throwable $failure) {
                    $this->reportUnrecorded($billable, $failure);
                }
            }
        }

        // 3. One line for what could not be told apart, not one per purchase.
        if ($unidentified > 0) {
            $this->log(
                'unrecordable_transaction',
                'RevenueCat returned one-off purchases without a store transaction id or a date; not recorded.',
                ['billable_id' => $billable->getKey(), 'purchases' => $unidentified],
            );
        }
    }

    protected function reportUnrecorded(Model $billable, Throwable $failure): void
    {
        report($failure);

        $this->log(
            'transaction_not_recorded',
            'A swept one-off purchase could not be recorded; the next sweep of this billable hands it over again.',
            ['billable_id' => $billable->getKey(), 'exception' => $failure::class],
        );
    }

    /**
     * Whether the event gives money back.
     *
     * RevenueCat has no refund event: it sends a `CANCELLATION`, either with
     * the customer support reason or with a negative price, which it documents
     * for refunds only.
     */
    protected function isRefund(): bool
    {
        return $this->eventType() === 'CANCELLATION'
            && ($this->eventText('cancel_reason') === 'CUSTOMER_SUPPORT' || $this->eventPrice() < 0);
    }

    /**
     * Whether the event is a purchase somebody paid for. An unknown price
     * counts as paid.
     *
     * `PRODUCT_CHANGE` is left out whatever price it carries: it names the
     * transaction being left behind, and the charge for the new product comes as
     * its own `RENEWAL` or `INITIAL_PURCHASE`.
     */
    protected function isPaidPurchase(): bool
    {
        $price = $this->eventPrice();

        return in_array($this->eventType(), ['INITIAL_PURCHASE', 'RENEWAL', 'NON_RENEWING_PURCHASE'], true)
            && $this->eventText('period_type') !== 'TRIAL'
            && ($price === null || $price > 0);
    }

    /**
     * Whether the event is about a one-off purchase. A refund does not name its
     * kind, but only a subscription has an expiry.
     */
    protected function isOneOffEvent(): bool
    {
        return match ($this->eventType()) {
            'NON_RENEWING_PURCHASE' => true,
            'CANCELLATION' => ($this->event['expiration_at_ms'] ?? null) === null,
            default => false,
        };
    }

    protected function productType(string $productId, bool $isOneOff): ProductType
    {
        $product = BillingCatalogue::productForStoreId($productId);

        if ($product !== null) {
            return $product['type'];
        }

        return $isOneOff ? ProductType::CONSUMABLE : ProductType::SUBSCRIPTION;
    }

    /**
     * The event's price as a plain number, to tell paid from free from
     * refunded. The dollar price answers when the one in the purchase currency
     * is missing, which is why this is no amount to store.
     */
    protected function eventPrice(): ?float
    {
        return $this->number($this->event['price_in_purchased_currency'] ?? $this->event['price'] ?? null);
    }

    /**
     * An amount in its currency's minor unit, without its sign, and the
     * currency; two nulls unless both are readable, since either alone says
     * nothing about what was paid.
     *
     * @return array{int, string}|array{null, null}
     */
    protected function minorPrice(mixed $amount, mixed $currency): array
    {
        $amount = $this->number($amount);
        $currency = is_string($currency) ? strtoupper($currency) : '';

        if ($amount === null || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            return [null, null];
        }

        return [(int) round(abs($amount) * 10 ** Currency::exponent($currency)), $currency];
    }

    protected function number(mixed $value): ?float
    {
        return is_int($value) || is_float($value) ? (float) $value : null;
    }

    protected function eventInstant(string $key): ?CarbonImmutable
    {
        $milliseconds = $this->event[$key] ?? null;

        return is_int($milliseconds) ? CarbonImmutable::createFromTimestampMs($milliseconds) : null;
    }

    protected function eventText(string $key): ?string
    {
        $value = $this->event[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * A store's transaction id as a string. RevenueCat's API answers an App
     * Store id as a JSON number and a webhook spells the same one as a string,
     * and the two have to be one key.
     */
    protected function storeId(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * Release the event id this delivery claimed, so a REDELIVERY is processed
     * rather than acknowledged as a no-op.
     *
     * The endpoint claims the id and dispatches inside one transaction, which is
     * the right shape for a queue that refuses the job: the claim rolls back
     * with the dispatch. But the work happens later, and the budget above
     * ({@see self::$tries} with {@see self::backoff()}) is spent inside about six
     * minutes, well inside RevenueCat's 5/10/20/40/80-minute retry schedule. So
     * without this every remaining delivery of the same id answers 200 having
     * done nothing, and a dropped `INITIAL_PURCHASE` is the failure this rail
     * cannot recover from on its own: the store will not resell what the
     * customer already owns.
     *
     * Releasing is safe BY CONSTRUCTION rather than by luck. This job is a
     * re-read-and-claim: the claim takes nothing from the event but identity and
     * ordering, {@see WritesEntitlement} drops any claim not strictly newer
     * than what is already on record for the same rail, and
     * {@see RecordsStoreTransaction} is told to expect the same transaction
     * twice. So a second processing of the same event converges instead of
     * double-applying, which is the property that makes releasing the dedup row
     * cheaper than keeping a burnt one.
     *
     * The exception is not handled here. This releases and returns; the failure
     * stays failed and stays recorded in `failed_jobs`.
     */
    public function failed(?Throwable $exception): void
    {
        $eventId = $this->event['id'] ?? null;

        // Narrowed rather than trusted: the endpoint only claims an id it has
        // already read as a non-empty string, so anything else here means no
        // claim was ever made and there is nothing to release.
        if (! is_string($eventId) || trim($eventId) === '') {
            return;
        }

        // VERBATIM, never trimmed: the endpoint claims `prefix . id` with the id
        // exactly as the payload spelled it, so trimming here would look for a
        // key nothing wrote and leave a padded id burnt. `appUserIds()` trims for
        // the opposite reason, and the two must not be made to match.
        $released = ProcessedWebhookEvent::query()
            ->where('event_id', self::CLAIM_PREFIX . $eventId)
            ->delete();

        $this->warn(
            'released_burnt_event_id',
            'A RevenueCat re-read failed permanently; its claimed event id is released so a '
            . 'redelivery is processed instead of acknowledged as a no-op.',
            [
                'exception' => $exception === null ? null : $exception::class,
                'released' => $released,
            ],
        );
    }

    /**
     * The subscribers this event requires a fresh read of.
     *
     * Normally one. A `TRANSFER` moves a subscription between App User IDs and
     * therefore between BILLABLE SUBJECTS, so both sides have to be re-read: the
     * destination gains an entitlement and the source loses one, and syncing only
     * the destination leaves a subject paying for a subscription that now funds
     * somebody else.
     *
     * Destinations are ordered before sources deliberately. Both writes are
     * independent, so if the job dies between them the customer is left holding
     * a tier rather than missing one.
     *
     * @return array<int, string>
     */
    protected function appUserIds(): array
    {
        $ids = array_merge(
            array_filter([$this->event['app_user_id'] ?? null], 'is_string'),
            array_filter((array) ($this->event['transferred_to'] ?? []), 'is_string'),
            array_filter((array) ($this->event['transferred_from'] ?? []), 'is_string'),
        );

        // TRIMMED, not merely filtered on a trimmed value. The two differ, and
        // the difference WOULD reach a customer: `$primary` in `handle()` is
        // built with `trim()`, so a padded `app_user_id` compared unequal to its
        // own loop entry, the alias fallback was refused for the event's OWN
        // subscriber, and the refusal said "transferred" about an id nothing had
        // transferred. Trimming here also makes the id handed to the billable
        // lookup and the one in the subscriber URL the same string in every case.
        return array_values(array_unique(array_filter(
            array_map('trim', $ids),
            fn (string $id): bool => $id !== '',
        )));
    }

    /**
     * The billable subject behind an App User ID, or null with a reason logged.
     *
     * The id is validated against the shape billable keys actually have BEFORE it
     * reaches a query. That is not belt-and-braces: on a UUID deployment the key
     * column is a PostgreSQL `uuid`, and a malformed value in `where id = ?` is a
     * 500 there and a clean null on SQLite, so without this guard the default
     * test engine could not see the failure production would get. An id nobody
     * here owns is not an error either; the webhook already answered 200 for it.
     */
    protected function resolveBillable(string $appUserId, bool $allowAliasFallback = false): ?Model
    {
        if (! TeamKey::looksLikeOne($appUserId)) {
            // Logged and never recorded: the other side of a transfer (an
            // anonymous source, typically) is no refusal of this delivery,
            // which can still apply in full to its own subscriber.
            if (! $allowAliasFallback) {
                $this->log(
                    'malformed_app_user_id',
                    'RevenueCat named a transferred app_user_id that cannot be a billable key; '
                    . 'entitlement left untouched. An alias cannot stand in for a transfer side, '
                    . 'because the two sides are different subscribers.',
                    ['app_user_id' => $appUserId],
                );

                return null;
            }

            // `app_user_id` is documented as the LAST SEEN id, and RevenueCat
            // instructs callers to "search both the `original_app_user_id` and
            // the `aliases` array". A subscriber whose last-seen id is one the
            // SDK generated (an anonymous `$RCAnonymousID:...` before `logIn`
            // ran) therefore arrives here malformed while the subject's own id
            // sits in the aliases, and refusing it is the failure this job's own
            // docblock calls the worst one available: a paying customer left on
            // free, with no self-serve recovery, because the store will not
            // resell what they already own.
            $alias = $this->unambiguousAliasKey();

            if ($alias === null) {
                $this->warn(
                    'malformed_app_user_id',
                    'RevenueCat named an app_user_id that cannot be a billable key, and no single '
                    . 'alias could stand in for it; entitlement left untouched.',
                    ['app_user_id' => $appUserId],
                );

                return null;
            }

            $appUserId = $alias;
        }

        /** @var class-string<Model> $model */
        $model = MagicStarter::billableModel();

        // A trashed billable is hidden, not gone: a cancelled store subscription
        // lets it be trashed mid-period, and an uncancellation must still reach
        // it, or the purge would force-delete a subject the store charges again.
        $query = $model::query();

        if (SoftDeletingTeams::usedBy($model)) {
            $query->withoutGlobalScope(SoftDeletingScope::class);
        }

        $billable = $query->find($appUserId);

        if (! $billable instanceof Model) {
            $this->warn(
                'unknown_billable',
                'RevenueCat named an app_user_id with no billable behind it; entitlement left untouched.',
                ['app_user_id' => $appUserId],
            );

            return null;
        }

        return $billable;
    }

    /**
     * The one alias on this event that could be a billable key, or null when
     * there is not exactly one.
     *
     * EXACTLY one, and the strictness is the whole point rather than caution.
     * `aliases` is "all App User IDs ever used by the subscriber", and an
     * application that calls `identify()` on every subject switch makes BOTH
     * subject ids aliases of a single subscriber when one owner moves between two
     * of their own subjects on one device. Taking "the first alias that parses"
     * would then hand one subject's subscription to the other, silently. Two
     * candidates is not a tie to break, it is a question this job cannot answer,
     * so it declines and says so.
     *
     * `original_app_user_id` is included as a candidate rather than preferred:
     * it is the FIRST id the subscriber ever used, which on such a switch is the
     * subject they left.
     */
    protected function unambiguousAliasKey(): ?string
    {
        $candidates = array_merge(
            array_filter([$this->event['original_app_user_id'] ?? null], 'is_string'),
            array_filter((array) ($this->event['aliases'] ?? []), 'is_string'),
        );

        $keys = array_values(array_unique(array_filter(
            array_map('trim', $candidates),
            fn (string $id): bool => $id !== '' && TeamKey::looksLikeOne($id),
        )));

        if (count($keys) !== 1) {
            if ($keys !== []) {
                $this->warn(
                    'ambiguous_aliases',
                    'RevenueCat named several aliases that could each be a billable; this job cannot '
                    . 'choose between them, so the entitlement is left untouched.',
                    ['alias_billable_keys' => $keys],
                );
            }

            return null;
        }

        return $keys[0];
    }

    /**
     * Turn one authoritative subscriber response into a claim, or into null when
     * the response cannot decide anything (which is never a revocation).
     *
     * `subscriber.subscriptions` is the map this reads, not
     * `subscriber.entitlements`: only the subscriptions carry the `store`, the
     * `is_sandbox` flag and the rail-native product id in its key, and those are
     * three of the fields the entitlement columns need.
     *
     * @param  array<string, mixed>  $subscriber
     */
    protected function claimFor(Model $billable, array $subscriber): ?EntitlementWrite
    {
        $all = is_array($subscriber['subscriptions'] ?? null) ? $subscriber['subscriptions'] : [];

        // 1. The sandbox gate, and it is the SECOND place this rail is gated:
        //    the webhook rejects a `SANDBOX` event, and `is_sandbox` is carried
        //    per subscription in the API response as well. A sandbox purchase
        //    granting a production paid tier is money out of the door, and it is
        //    equally no evidence that a production tier ENDED, so a subscriber
        //    holding nothing else is left exactly as it was.
        //    Decided for THIS billable: the webhook may have let the event in
        //    through an allowlisted alias of somebody else.
        $production = $this->acceptsSandbox($billable)
            ? $all
            : array_filter($all, fn (mixed $subscription): bool => ! $this->isSandbox($subscription));

        if ($production === [] && $all !== []) {
            $this->warn(
                'sandbox_only_subscriber',
                'Every RevenueCat subscription for this billable is a sandbox purchase; entitlement left untouched.',
                ['billable_id' => $billable->getKey()],
                $billable,
            );

            return null;
        }

        // 2. A subscription with no readable date can neither grant nor expire,
        //    so it is dropped rather than read as expired. Dropping the last one
        //    means the response cannot decide anything at all.
        $dated = array_filter($production, fn (mixed $subscription): bool => $this->hasReadableDates($subscription));

        if ($dated === [] && $production !== []) {
            $this->warn(
                'undated_subscriptions',
                'RevenueCat returned subscriptions with no readable expiry; entitlement left untouched.',
                ['billable_id' => $billable->getKey(), 'product_ids' => array_keys($production)],
                $billable,
            );

            return null;
        }

        // 3. Only the stores this feeder OWNS. A subscriber can hold a
        //    subscription sold by a rail this job does not feed (`stripe`,
        //    `promotional`, `amazon`), and this check used to sit on the ranked
        //    WINNER instead of here. That let one foreign subscription reaching
        //    furthest into the future hide every store subscription behind it:
        //    the winner was refused as unfed, and nothing ever looked at the
        //    rest, so a live App Store purchase went unclaimed while a
        //    promotional grant with a later date sat in front of it.
        $owned = array_filter(
            $dated,
            fn (mixed $subscription): bool => BillingProvider::fromRevenueCatStore(
                is_array($subscription) ? ($subscription['store'] ?? null) : null,
            ) instanceof BillingProvider,
        );

        if (count($owned) !== count($dated)) {
            $this->warn(
                'unfed_store',
                'RevenueCat reports subscriptions from a store this feeder does not own; they are ignored.',
                [
                    'billable_id' => $billable->getKey(),
                    'ignored_product_ids' => array_keys(array_diff_key($dated, $owned)),
                ],
            );
        }

        // Everything the subscriber holds belongs to another rail. There is
        // nothing for this feeder to claim and nothing it may revoke, because a
        // rail may only revoke what it granted.
        //
        // The `$dated !== []` half is load-bearing: when the subscriber holds
        // NOTHING at all, both arrays are empty and the walk must continue to
        // the revocation path below, which is exactly how an EXPIRATION is
        // honoured. Returning early on an empty `$owned` alone would silently
        // turn every expiry into a no-op.
        if ($owned === [] && $dated !== []) {
            return null;
        }

        $ranked = $this->rankedByExpiry($owned);
        $live = array_filter($ranked, fn (array $subscription): bool => $this->isLive($subscription));
        $pending = array_filter($ranked, fn (array $subscription): bool => $this->mayStillCharge($subscription));

        // The store that will charge again is a fact of this read, whatever the
        // write below decides, so it is pinned beside the claim. An ended
        // subscription the store may still charge counts here and not in
        // `$pending`: the plan is over for the tier, and the customer gets
        // billed when a retry goes through, so nobody may sell them a second
        // one meanwhile.
        $this->pinChargingProvider($billable, $this->chargingProvider(array_filter(
            $ranked,
            fn (array $subscription): bool => $this->mayStillCharge($subscription)
                || $this->mayChargeAfterItsEnd($subscription),
        )));

        // 4. The subscription that decides is the live one reaching furthest
        //    into the future. Deliberately NOT "the highest tier among the live
        //    ones": ranking tiers is the write action's job, and a second
        //    definition of which tier is higher would be free to disagree with
        //    the one the action already enforces.
        return $live === []
            ? $this->revocation($billable, $subscriber, $ranked)
            : $this->grant(
                $billable,
                $subscriber,
                (string) array_key_first($live),
                (array) reset($live),
                $this->anyRenews($pending),
            );
    }

    /**
     * The claim a live subscription makes.
     *
     * @param  array<string, mixed>  $subscriber
     * @param  array<string, mixed>  $subscription
     * @param  bool|null  $renews  Across every subscription that has not ended, not only this one; see
     *                             {@see self::anyRenews()}.
     */
    protected function grant(
        Model $billable,
        array $subscriber,
        string $productId,
        array $subscription,
        ?bool $renews,
    ): ?EntitlementWrite {
        // The store is known to be one this feeder owns: `claimFor` filters the
        // whole set before ranking it, so a foreign rail's subscription can no
        // longer reach this method at all, let alone mask the ones behind it.
        $provider = BillingProvider::fromRevenueCatStore($subscription['store'] ?? null);

        if (! $provider instanceof BillingProvider) {
            throw new RuntimeException(
                'A subscription from an unowned store reached grant(); claimFor is '
                . 'supposed to have filtered it out before ranking.',
            );
        }

        // An unmapped product is a CONFIG gap, exactly as an unmapped Stripe
        // price is: the absence of a reason to grant is not a reason to revoke.
        // It matters more here, because an adopter creates their store products
        // by hand in App Store Connect and Play Console, so until a human puts
        // their ids on a catalogue product, every event lands on this branch. If it
        // downgraded anybody, going live would be a mass revocation.
        $composedId = $this->composedProductId($productId, $subscription);
        $mapped = $this->planFor($productId, $composedId, $provider);

        if ($mapped === null) {
            $this->warn(
                'unmapped_product',
                'A RevenueCat product id is not mapped to a plan; entitlement left untouched.',
                ['billable_id' => $billable->getKey(), 'product_id' => $composedId],
                $billable,
            );

            return null;
        }

        ['plan' => $plan, 'productId' => $storedProductId] = $mapped;

        // Apple Family Sharing: the access is real and the store granted it, so
        // refusing it would deny a tier the customer genuinely has. But the
        // subject holding it is not the one whose owner paid, which is worth an
        // operator's attention under an owner-only purchase rule.
        if ($this->isFamilyShared($subscription)) {
            $this->warn(
                'family_shared_entitlement',
                'A RevenueCat entitlement arrived through family sharing; granted, and worth an eye.',
                ['billable_id' => $billable->getKey(), 'product_id' => $productId],
            );
        }

        return new EntitlementWrite(
            billable: $billable,
            plan: $plan,
            status: $this->grantingStatus($subscription),
            provider: $provider,
            eventAt: $this->eventAt(),
            // AUTHORITATIVE, and it is the whole design of this job: the event
            // is a dirty signal and every field here comes from re-reading
            // `GET /v1/subscribers`. A store purchase is therefore allowed to
            // move the record, which is what makes a web-to-store migration
            // land rather than being refused as a same-tier duplicate.
            authoritative: true,
            source: $this->source,
            providerStatus: $this->eventType(),
            productId: $storedProductId,
            currentPeriodEnd: $this->instant($subscription['expires_date'] ?? null),
            renews: $renews,
            gracePeriodEndsAt: $this->instant($subscription['grace_period_expires_date'] ?? null),
            manageUrl: $this->manageUrl($subscriber),
            eventId: $this->deliveryId(),
        );
    }

    /**
     * The claim an authoritative read with nothing live makes.
     *
     * @param  array<string, mixed>  $subscriber
     * @param  array<string, array<string, mixed>>  $ranked  every admissible
     *                                                       subscription, expiry-desc
     */
    protected function revocation(Model $billable, array $subscriber, array $ranked): ?EntitlementWrite
    {
        // A trial or an earned month is no store's to revoke. The sweep reads such a billable for its one-off
        // purchases, and would record the same refused claim on every run.
        if ($this->source === BillingSource::RECONCILE && $this->isOnPlanTime($billable)) {
            return null;
        }

        $latest = $ranked === [] ? null : (array) reset($ranked);
        $provider = $this->revokingProvider($billable, $latest);

        if (! $provider instanceof BillingProvider) {
            $this->warn(
                'nothing_to_revoke',
                'RevenueCat has nothing live for this billable and no store rail granted its plan; left untouched.',
                [
                    'billable_id' => $billable->getKey(),
                    'stored_provider' => $this->stringAttribute($billable, 'plan_provider'),
                ],
                $billable,
            );

            return null;
        }

        return new EntitlementWrite(
            billable: $billable,
            // No tier: the authoritative read found nothing live, so the store
            // owes this subject nothing. Naming a free tier here would claim the
            // store sold them the cheapest one, which no store event ever says.
            plan: null,
            status: $this->revokedStatus($latest),
            provider: $provider,
            eventAt: $this->eventAt(),
            // Authoritative for the same reason: this revocation is what the
            // fresh read SHOWED, not what the event was called.
            authoritative: true,
            source: $this->source,
            providerStatus: $this->eventType(),
            productId: $ranked === [] ? null : (string) array_key_first($ranked),
            // No period is carried forward: a subscription that has run out has
            // no period left to run and no dunning window open. `renews` is the
            // one thing this path does know, and it is false.
            renews: false,
            manageUrl: $this->manageUrl($subscriber),
            eventId: $this->deliveryId(),
            endedAt: $this->storeEndOfAccess($billable, $latest),
        );
    }

    /**
     * When the store's access stopped: the expiry of its newest subscription, or the end of that
     * one's grace window.
     *
     * Only for the period on record or a later one. An older subscription's expiry says nothing
     * about a plan bought since, such as a one-off purchase with no period.
     *
     * @param  array<string, mixed>|null  $latest  the newest subscription the read holds
     */
    protected function storeEndOfAccess(Model $billable, ?array $latest): ?CarbonInterface
    {
        // The revocation overwrites this column, so one that cannot be read must not stop it.
        try {
            $recorded = $this->dateAttribute($billable, 'plan_current_period_end');
        } catch (InvalidFormatException $exception) {
            BillingLog::warning('A stored period end could not be read; the loss is dated by its report.', [
                'billable_id' => $billable->getKey(),
                'reason' => 'unreadable_stored_entitlement',
                'exception' => $exception->getMessage(),
            ]);

            return null;
        }

        $expired = $this->instant($latest['expires_date'] ?? null);
        $graceEnded = $this->instant($latest['grace_period_expires_date'] ?? null);
        $end = $graceEnded !== null && $expired?->lessThan($graceEnded) ? $graceEnded : $expired;

        if ($recorded === null || $end === null || $end->lessThan($recorded) || $end->isFuture()) {
            return null;
        }

        return $end;
    }

    /**
     * Which rail a revocation is made on behalf of.
     *
     * Read from the expired subscription itself when there is one. When the read
     * is empty there is no `store` field to read, and the rail whose absence is
     * being confirmed is the one on record: this is safe here precisely because
     * the App User ID IS the billable key, so a resolvable subject plus an empty
     * response cannot mean "we read somebody else's subscriber".
     *
     * Null when the plan on record was not sold by a store. This feeder must not
     * revoke a Stripe or an operator-granted plan; the write action would drop
     * the attempt anyway, and a claim nobody is entitled to make is better not
     * made.
     *
     * @param  array<string, mixed>|null  $latest
     */
    protected function revokingProvider(Model $billable, ?array $latest): ?BillingProvider
    {
        $fromRead = $latest === null ? null : BillingProvider::fromRevenueCatStore($latest['store'] ?? null);

        if ($fromRead instanceof BillingProvider) {
            return $fromRead;
        }

        $stored = BillingProvider::fromWire($this->stringAttribute($billable, 'plan_provider'));

        return $stored->isStore() ? $stored : null;
    }

    /**
     * Where a still-entitled subscription stands, in the neutral vocabulary.
     *
     * An open grace window outranks everything else: it is what says the store
     * is still trying to charge, and it is why a billing issue keeps its tier.
     *
     * @param  array<string, mixed>  $subscription
     */
    protected function grantingStatus(array $subscription): PlanStatus
    {
        $grace = $this->instant($subscription['grace_period_expires_date'] ?? null);

        return match (true) {
            $grace !== null && $grace->greaterThan(CarbonImmutable::now()) => PlanStatus::GRACE,
            ($subscription['billing_issues_detected_at'] ?? null) !== null => PlanStatus::PAST_DUE,
            ($subscription['period_type'] ?? null) === 'trial' => PlanStatus::TRIALING,
            default => PlanStatus::ACTIVE,
        };
    }

    /**
     * How a finished subscription finished.
     *
     * `PAUSED` is reachable only here, and only once the pause is IN EFFECT: a
     * pending Play pause still has a future `expires_date`, so it is live and
     * keeps its tier. What lands here is the `EXPIRATION` that follows.
     *
     * @param  array<string, mixed>|null  $subscription
     */
    protected function revokedStatus(?array $subscription): PlanStatus
    {
        if ($subscription === null) {
            return PlanStatus::EXPIRED;
        }

        $resume = $this->instant($subscription['auto_resume_date'] ?? null);

        return match (true) {
            $resume !== null && $resume->greaterThan(CarbonImmutable::now()) => PlanStatus::PAUSED,
            ($subscription['refunded_at'] ?? null) !== null,
            ($subscription['unsubscribe_detected_at'] ?? null) !== null => PlanStatus::CANCELED,
            default => PlanStatus::EXPIRED,
        };
    }

    /**
     * Whether the subscription still rolls over.
     *
     * An ABSENT key leaves the column null rather than assuming it renews, the
     * same discipline the Stripe feeder applies to `cancel_at_period_end`: null
     * means the rail has not said, which is a different claim from false.
     *
     * @param  array<string, mixed>  $subscription
     */
    protected function renews(array $subscription): ?bool
    {
        if (! array_key_exists('unsubscribe_detected_at', $subscription)) {
            return null;
        }

        return $subscription['unsubscribe_detected_at'] === null;
    }

    /**
     * Whether any subscription that has not ended will charge again: it rolls
     * over, or the store is retrying a charge ({@see self::chargesAgain()}).
     *
     * The deciding subscription sets the tier, but the renewal flag answers a
     * different question, "will a store charge this subject again", which the
     * deletion guard reads. So it reads every subscription that may still
     * charge ({@see self::mayStillCharge()}), not only the live ones: a
     * cancelled plan in front of a renewing one on the other store, a deferred
     * Play replacement that has not begun, or a paused Play subscription due to
     * resume must each record true. Unknown (null) outranks false: a
     * subscription the rail has not described may still renew.
     *
     * @param  array<string, array<string, mixed>>  $pending
     */
    protected function anyRenews(array $pending): ?bool
    {
        $answers = array_map(fn (array $subscription): ?bool => $this->chargesAgain($subscription), $pending);

        if (in_array(true, $answers, true)) {
            return true;
        }

        return in_array(null, $answers, true) ? null : false;
    }

    /**
     * Whether the store will charge for this subscription again.
     *
     * It renews, or the store is still retrying a charge for it: RevenueCat
     * reports a billing issue together with `unsubscribe_detected_at`, so the
     * renewal answer alone would read a subscription in billing retry as done.
     *
     * @param  array<string, mixed>  $subscription
     */
    protected function chargesAgain(array $subscription): ?bool
    {
        if (($subscription['billing_issues_detected_at'] ?? null) !== null) {
            return true;
        }

        return $this->renews($subscription);
    }

    /**
     * The store of the furthest-reaching subscription that will charge again,
     * or null when none will.
     *
     * It can differ from the tier's provider: a cancelled App Store annual sets
     * the tier while a Play monthly still renews, and the deletion refusal has
     * to name Play.
     *
     * @param  array<string, array<string, mixed>>  $pending  Ranked furthest first.
     */
    protected function chargingProvider(array $pending): ?BillingProvider
    {
        foreach ($pending as $subscription) {
            if ($this->chargesAgain($subscription) === true) {
                return BillingProvider::fromRevenueCatStore($subscription['store'] ?? null);
            }
        }

        return null;
    }

    /**
     * Record the store that will charge this billable again.
     *
     * Through the base query builder, so `updated_at` does not move for a
     * column the customer never touched, and only where the adopter has
     * published `add_plan_charging_provider_to_billable_table.php`: a job that
     * could never succeed would retry and drop the grant beside it.
     */
    protected function pinChargingProvider(Model $billable, ?BillingProvider $provider): void
    {
        $schema = $billable->getConnection()->getSchemaBuilder();

        if (! $schema->hasColumn($billable->getTable(), 'plan_charging_provider')) {
            return;
        }

        $billable->newQueryWithoutScopes()
            ->whereKey($billable->getKey())
            ->toBase()
            ->update([
                'plan_charging_provider' => $provider?->value,
            ]);
    }

    /**
     * The store's own management surface for this subscriber.
     *
     * Passed through rather than hardcoded per platform. RevenueCat returns it
     * (`https://apps.apple.com/account/subscriptions` and the Play equivalent),
     * it is the only source `plan_manage_url` has on a store rail, and a store
     * that moves its management page then needs no app release.
     *
     * @param  array<string, mixed>  $subscriber
     */
    protected function manageUrl(array $subscriber): ?string
    {
        $url = $subscriber['management_url'] ?? null;

        return is_string($url) && trim($url) !== '' ? $url : null;
    }

    /**
     * The tier a rail-native product id grants, or null when the map does not
     * name it.
     *
     * The tier arrives as a plain string because the tier vocabulary belongs to
     * the consuming application; this package has no opinion about what any of
     * them means. A catalogue product's `refs.app_store` and `refs.play` are the
     * store rail's half of the same question `refs.stripe_price` answers for the
     * card rail, and a product that is not a subscription, or names no tier,
     * reads as unmapped rather than granting a tier nobody sold: a one-off
     * product carrying a `tier` is refused here exactly as the card rail
     * refuses it.
     *
     * Google Play does not arrive as `<subscription_id>:<base_plan_id>` here: the
     * v1 API keys `subscriber.subscriptions` by the BARE subscription id and
     * names the base plan in `product_plan_identifier`, which is why
     * {@see self::composedProductId()} builds the catalogue's ref. The lookup
     * order is the composed id exactly, then the raw key exactly (every App
     * Store id), then, on Play only, the bare subscription id, which names the
     * TIER (the catalogue keeps one tier per Play subscription) and never a
     * product or a cycle, so the stored product id is null on that last path.
     *
     * @return array{plan: string, productId: ?string}|null
     */
    protected function planFor(string $rawId, string $composedId, BillingProvider $provider): ?array
    {
        foreach (array_unique([$composedId, $rawId]) as $candidate) {
            $product = BillingCatalogue::productForStoreId($candidate);

            if ($product !== null && $product['type'] === ProductType::SUBSCRIPTION && $product['tier'] !== null) {
                return ['plan' => $product['tier'], 'productId' => $candidate];
            }
        }

        if ($provider !== BillingProvider::PLAY_STORE) {
            return null;
        }

        foreach (BillingCatalogue::products() as $product) {
            $play = $product['refs'][BillingChannel::PLAY->value];

            if (
                $product['type'] === ProductType::SUBSCRIPTION
                && $product['tier'] !== null
                && $play !== null
                && BillingCatalogue::playSubscriptionId($play) === $rawId
            ) {
                return ['plan' => $product['tier'], 'productId' => null];
            }
        }

        return null;
    }

    /**
     * The id a Play subscription is known by in the catalogue,
     * `<subscription_id>:<base_plan_id>`, or the raw key when the subscription
     * names no base plan (an App Store id, or a Play purchase the API gave none).
     *
     * @param  array<string, mixed>  $subscription
     */
    protected function composedProductId(string $rawId, array $subscription): string
    {
        $basePlan = $subscription['product_plan_identifier'] ?? null;

        return is_string($basePlan) && trim($basePlan) !== '' ? "{$rawId}:{$basePlan}" : $rawId;
    }

    /**
     * Whether sandbox purchases count for this billable: the deployment accepts
     * them for everybody, or `sandbox_app_user_ids` names this billable's KEY
     * (the App Review account). Absent config means no, which is the direction
     * that cannot cost money.
     *
     * Per billable and never per event, so the reconciler, which runs this job
     * once per billable, is bound by the same list, and an event that named a
     * listed key only in an alias or on the other side of a transfer cannot
     * carry that permission to the subscriber it resolved.
     */
    protected function acceptsSandbox(Model $billable): bool
    {
        if ((bool) config('magic-starter.billing.revenuecat.accept_sandbox', false)) {
            return true;
        }

        $allowlist = (array) config('magic-starter.billing.revenuecat.sandbox_app_user_ids', []);

        return in_array((string) $billable->getKey(), array_filter($allowlist, 'is_string'), true);
    }

    /**
     * @param  mixed  $subscription  one `subscriber.subscriptions` entry
     */
    protected function isSandbox(mixed $subscription): bool
    {
        return is_array($subscription) && ($subscription['is_sandbox'] ?? false) === true;
    }

    /**
     * @param  array<string, mixed>  $subscription
     */
    protected function isFamilyShared(array $subscription): bool
    {
        return strtoupper((string) ($subscription['ownership_type'] ?? '')) === 'FAMILY_SHARED';
    }

    /**
     * Whether a subscription carries at least one date this build can read, and
     * is therefore able to say something about entitlement.
     */
    protected function hasReadableDates(mixed $subscription): bool
    {
        if (! is_array($subscription)) {
            return false;
        }

        return $this->instant($subscription['expires_date'] ?? null) !== null
            || $this->instant($subscription['grace_period_expires_date'] ?? null) !== null;
    }

    /**
     * Whether a subscription entitles now: it has begun, and the paid period,
     * or the dunning window the store is retrying inside, reaches into the
     * future.
     *
     * @param  array<string, mixed>  $subscription
     */
    protected function isLive(array $subscription): bool
    {
        $now = CarbonImmutable::now();

        // A deferred Play replacement (a downgrade, or a change set to apply at
        // renewal) is issued at once with a `purchase_date` in the future: its
        // entitlement begins when the item it replaces expires. It also expires
        // later than that item, so read as live it would win the ranking and
        // move the tier before the period the customer paid for has run out.
        $begins = $this->instant($subscription['purchase_date'] ?? null);

        if ($begins !== null && $begins->greaterThan($now)) {
            return false;
        }

        // `refunded_at` is deliberately NOT read here, and this comment exists so
        // it is not added back. It was, briefly, on the reasoning that an Apple
        // refund might leave `expires_date` in the future and hand out months of
        // free service. RevenueCat's own documentation refutes the premise:
        // "this doesn't mean that a subscription's autorenewal preference has
        // been deactivated since refunds can be given without canceling a
        // subscription. Check the current subscription status to see whether the
        // subscription is still active."
        //
        // So a refunded subscription with a future `expires_date` is a state the
        // vendor documents as LIVE, and refusing it would have made this the one
        // place in this class where an ambiguity resolves toward taking a tier
        // away from somebody who may still be paying, against the doctrine at the
        // top of the file. The dates are the status RevenueCat tells us to check,
        // and a refund that really did end the subscription moves them.
        //
        // {@see revokedStatus()} still reads the field, which is correct: there
        // it only NAMES a revocation the dates already decided.
        foreach (['expires_date', 'grace_period_expires_date'] as $field) {
            $instant = $this->instant($subscription[$field] ?? null);

            if ($instant !== null && $instant->greaterThan($now)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a subscription has not ended and so may still charge: it is live,
     * or it is a deferred Play replacement whose `purchase_date` is still ahead,
     * or it is a paused Play subscription whose `auto_resume_date` is still
     * ahead.
     *
     * Wider than {@see self::isLive()} on purpose. Neither of the two extra
     * states entitles today, so neither may decide the tier, but the store will
     * bill both later, and the renewal flag built from this set is what holds
     * the deletion guard. Reading too much here costs a refused deletion;
     * reading too little lets a subject go that a store then charges.
     *
     * @param  array<string, mixed>  $subscription
     */
    protected function mayStillCharge(array $subscription): bool
    {
        if ($this->isLive($subscription)) {
            return true;
        }

        $now = CarbonImmutable::now();

        foreach (['purchase_date', 'auto_resume_date'] as $field) {
            $instant = $this->instant($subscription[$field] ?? null);

            if ($instant !== null && $instant->greaterThan($now)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an ended subscription may still be charged.
     *
     * Either the store is retrying a failed renewal, or the renewal is due and
     * not reported yet: the read can fall between the expiry and RevenueCat
     * learning what became of it.
     *
     * RevenueCat clears `billing_issues_detected_at` when a charge succeeds and
     * says nothing when the store gives up, so the end is worked out from
     * {@see self::BILLING_RETRY_DAYS}. A customer who cancels during the retry
     * reads the same as one who does not, and stays on record until then. A
     * refund ends it only when it came after the failure: one given for an
     * earlier period leaves the subscription renewing.
     *
     * @param  array<string, mixed>  $subscription
     */
    protected function mayChargeAfterItsEnd(array $subscription): bool
    {
        $expires = $this->instant($subscription['expires_date'] ?? null);

        if ($expires === null) {
            return false;
        }

        $failed = $this->instant($subscription['billing_issues_detected_at'] ?? null);
        $refunded = $this->instant($subscription['refunded_at'] ?? null);

        if ($failed === null) {
            return $refunded === null
                && $this->renews($subscription) === true
                && $expires->addHours(self::RENEWAL_REPORT_HOURS)->greaterThan(CarbonImmutable::now());
        }

        if ($refunded !== null && $refunded->greaterThanOrEqualTo($failed)) {
            return false;
        }

        return $expires->addDays(self::BILLING_RETRY_DAYS)->greaterThan(CarbonImmutable::now());
    }

    /**
     * The admissible subscriptions, furthest-reaching first, product ids kept as
     * keys because the key IS the rail-native product id.
     *
     * @param  array<string, mixed>  $subscriptions
     * @return array<string, array<string, mixed>>
     */
    protected function rankedByExpiry(array $subscriptions): array
    {
        uasort(
            $subscriptions,
            fn (mixed $a, mixed $b): int => $this->reachOf($b) <=> $this->reachOf($a),
        );

        /** @var array<string, array<string, mixed>> $subscriptions */
        return $subscriptions;
    }

    /**
     * How far into the future a subscription reaches, as a timestamp, taking
     * whichever of its two windows lasts longer.
     */
    protected function reachOf(mixed $subscription): int
    {
        if (! is_array($subscription)) {
            return 0;
        }

        $reach = 0;

        foreach (['expires_date', 'grace_period_expires_date'] as $field) {
            $instant = $this->instant($subscription[$field] ?? null);

            if ($instant !== null) {
                $reach = max($reach, $instant->getTimestamp());
            }
        }

        return $reach;
    }

    /**
     * The event's OWN timestamp, which is what orders one delivery against
     * another inside the write action.
     *
     * Never `now()`: receipt time only ever increases, so a feeder stamping it
     * would read every write as the freshest truth on record and disarm the
     * monotonic rule while satisfying every type check. RevenueCat puts
     * `event_timestamp_ms` on every event and reuses it across retries, so the
     * fallback is unreachable in practice; it is the epoch rather than `now()`
     * because a degenerate timestamp has to LOSE to a real one.
     */
    protected function eventAt(): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestampMs((int) ($this->event['event_timestamp_ms'] ?? 0));
    }

    /**
     * The rail's own word for what happened, kept verbatim in
     * `plan_provider_status`, which gates nothing.
     *
     * The event type is the nearest thing the store rail has to a status string:
     * the API response carries dates and flags but no status word at all. Stored
     * so an operator can see WHICH delivery last wrote a billable's entitlement.
     */
    protected function eventType(): ?string
    {
        $type = $this->event['type'] ?? null;

        return is_string($type) && $type !== '' ? $type : null;
    }

    /**
     * RevenueCat's own id for the delivery behind this re-read, or null when
     * there was no delivery.
     *
     * Only a WEBHOOK-sourced job has one. The reconciler builds a synthetic
     * event whose `id` names the sweep for the log, and that id would read in
     * the history as a RevenueCat event nobody can find in RevenueCat.
     */
    protected function deliveryId(): ?string
    {
        if ($this->source !== BillingSource::WEBHOOK) {
            return null;
        }

        return (string) ($this->event['id'] ?? '') ?: null;
    }

    /**
     * Parse one RevenueCat date, or null when there is nothing readable there.
     *
     * The caller decides what null MEANS, and every caller here treats it as
     * "this subscription cannot decide anything" rather than as "expired", which
     * is why an unreadable date is reported by the caller rather than swallowed:
     * a subscription with no readable window is dropped and logged in
     * {@see self::claimFor()}.
     */
    protected function instant(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (InvalidFormatException) {
            return null;
        }
    }

    /**
     * Report a decision not to write, or the release of a burnt claim
     * ({@see self::failed()}), with the reason and the event behind it.
     *
     * Warning level for every case, because each one means a paying customer's
     * entitlement did not move when a store said something about it. The
     * `reason` field is what a test asserts on: it distinguishes the guard that
     * fired from every other guard that would also have left the row alone.
     *
     * A refusal that passes {@see self::shouldRecord()} also leaves a
     * `delivery_refused` row. The recorder is resolved here and not injected
     * into {@see self::handle()}: the reconciler calls `handle()` directly, so
     * its signature is a contract this job does not get to widen.
     *
     * @param  array<string, mixed>  $context
     * @param  Model|null  $billable  The subscriber the refusal is about, when the call site has resolved one.
     */
    protected function warn(string $reason, string $message, array $context = [], ?Model $billable = null): void
    {
        $this->log($reason, $message, $context);

        $recorder = app(BillingEventRecorder::class);

        if (! $this->shouldRecord($reason, $recorder)) {
            return;
        }

        $recorder->record(
            type: BillingEventType::DELIVERY_REFUSED,
            source: $this->source,
            billable: $billable,
            provider: BillingProvider::fromRevenueCatStore($this->event['store'] ?? null),
            reason: $reason,
            externalId: $this->deliveryId(),
            properties: [
                'event_type' => $this->eventType(),
                ...$context,
            ],
        );
    }

    /**
     * The warning line alone, for a decision that is no refusal of this
     * delivery and so must never leave a row.
     *
     * @param  array<string, mixed>  $context
     */
    protected function log(string $reason, string $message, array $context = []): void
    {
        BillingLog::warning($message, [
            'reason' => $reason,
            'event_id' => $this->event['id'] ?? null,
            'event_type' => $this->eventType(),
            ...$context,
        ]);
    }

    /**
     * Whether a refusal earns a row, which is the one gate between this job and
     * a table flooded by the reconciler or by retries.
     *
     * 1. WEBHOOK only. The reconciler re-runs this job for every subscriber on
     *    every sweep and would write the same refusal each time; its own run
     *    already reports a per-run summary.
     * 2. Allow-listed, plus `released_burnt_event_id`, which only
     *    {@see self::failed()} raises.
     * 3. Once per delivery and reason, by what is on record rather than by
     *    attempt number: a retry re-runs the same decision on the same delivery,
     *    and an attempt gate lost every refusal decided after the authoritative
     *    read whenever attempt 1 failed on that read.
     */
    protected function shouldRecord(string $reason, BillingEventRecorder $recorder): bool
    {
        if ($this->source !== BillingSource::WEBHOOK) {
            return false;
        }

        if ($reason !== 'released_burnt_event_id' && ! in_array($reason, self::RECORDED_REFUSALS, true)) {
            return false;
        }

        return ! $recorder->recorded(BillingEventType::DELIVERY_REFUSED, $this->deliveryId(), $reason);
    }
}
