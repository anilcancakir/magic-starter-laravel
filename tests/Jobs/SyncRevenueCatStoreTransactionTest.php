<?php

namespace AnilcanCakir\MagicStarter\Tests\Jobs;

use AnilcanCakir\MagicStarter\Actions\DiscardStoreTransaction;
use AnilcanCakir\MagicStarter\Contracts\RecordsStoreTransaction;
use AnilcanCakir\MagicStarter\Enums\BillingProvider;
use AnilcanCakir\MagicStarter\Enums\BillingSaleKind;
use AnilcanCakir\MagicStarter\Enums\BillingSource;
use AnilcanCakir\MagicStarter\Enums\ProductType;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Jobs\SyncRevenueCatEntitlement;
use AnilcanCakir\MagicStarter\Models\BillingSale;
use AnilcanCakir\MagicStarter\Support\RevenueCatClient;
use AnilcanCakir\MagicStarter\Support\StoreTransaction;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteUser;
use AnilcanCakir\MagicStarter\Tests\Support\StoreTransactionLedger;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * Which store purchases the re-read job hands to {@see RecordsStoreTransaction},
 * with what in them, and what a failing recorder may cost.
 *
 * The event shapes follow RevenueCat's published sample webhooks.
 */
class SyncRevenueCatStoreTransactionTest extends TestCase
{
    protected const SUBSCRIPTION = 'starter_pro_monthly';

    protected StoreTransactionLedger $ledger;

    /**
     * @param  \Illuminate\Foundation\Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set([
            'database.default' => 'testing',
            'database.connections.testing' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
            'queue.failed.database' => 'testing',
            'magic-starter.features' => [Features::billing()],
            'magic-starter.billing.billable' => 'user',
            'magic-starter.billing.tier_order' => ['free', 'pro'],
            'magic-starter.billing.products' => [
                'pro_monthly' => [
                    'type' => 'subscription',
                    'tier' => 'pro',
                    'cycle' => 'monthly',
                    'refs' => ['app_store' => self::SUBSCRIPTION],
                ],
                'unlock' => [
                    'type' => 'non_consumable',
                    'refs' => ['app_store' => 'starter_unlock'],
                ],
            ],
            'magic-starter.billing.revenuecat.secret_api_key' => 'sk_test_revenuecat_secret',
            'magic-starter.billing.revenuecat.base_url' => RevenueCatClient::DEFAULT_BASE_URL,
            'magic-starter.billing.revenuecat.accept_sandbox' => false,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo($this->now());

        foreach ([
            'create_users_table.php',
            'add_entitlement_provenance_to_billable_table.php',
            'add_plan_charging_provider_to_billable_table.php',
            'create_processed_webhook_events_table.php',
            'create_billing_events_table.php',
            'create_billing_sales_table.php',
        ] as $migration) {
            (require __DIR__ . '/../../database/migrations/' . $migration)->up();
        }

        (require __DIR__ . '/../../vendor/orchestra/testbench-core/laravel/migrations/'
            . '0001_01_01_000002_testbench_create_jobs_table.php')->up();

        $this->ledger = new StoreTransactionLedger;
        $this->app->instance(RecordsStoreTransaction::class, $this->ledger);
    }

    public function test_an_initial_purchase_is_recorded_with_everything_the_event_says(): void
    {
        $billable = $this->makeBillable();

        $this->sync($this->event('INITIAL_PURCHASE', $billable, [
            'id' => 'event-1',
            'transaction_id' => '100000000000002',
            'original_transaction_id' => '100000000000000',
        ]));

        $transaction = $this->onlyTransaction();
        $this->assertTrue($billable->is($transaction->billable));
        $this->assertSame(BillingProvider::APP_STORE, $transaction->provider);
        $this->assertSame(ProductType::SUBSCRIPTION, $transaction->type);
        $this->assertSame('100000000000002', $transaction->transactionId);
        $this->assertSame('100000000000000', $transaction->originalTransactionId);
        $this->assertSame(self::SUBSCRIPTION, $transaction->productId);
        $this->assertSame(999, $transaction->priceMinor);
        $this->assertSame('EUR', $transaction->currency);
        $this->assertFalse($transaction->sandbox);
        $this->assertSame($this->purchasedAt()->getTimestampMs(), $transaction->purchasedAt->getTimestampMs());
        $this->assertFalse($transaction->isRefund());
        $this->assertSame('event-1', $transaction->eventId);
        $this->assertSame('pro', $billable->refresh()->getAttribute('plan'));
    }

    public function test_a_renewal_is_recorded(): void
    {
        $this->sync($this->event('RENEWAL', $this->makeBillable()));

        $this->assertSame(999, $this->onlyTransaction()->priceMinor);
    }

    /**
     * A one-off purchase grants no entitlement, so the write path has nothing
     * to do and the purchase still has to arrive.
     */
    public function test_a_non_renewing_purchase_is_recorded_as_a_consumable(): void
    {
        $billable = $this->makeBillable();

        $this->sync(
            $this->event('NON_RENEWING_PURCHASE', $billable, [
                'product_id' => '2100_tokens',
                'expiration_at_ms' => null,
            ]),
            subscriptions: [],
        );

        $transaction = $this->onlyTransaction();
        $this->assertSame(ProductType::CONSUMABLE, $transaction->type);
        $this->assertSame('2100_tokens', $transaction->productId);
        $this->assertNull($billable->refresh()->getAttribute('plan'));
    }

    public function test_the_catalogue_names_the_type_of_a_product_it_lists(): void
    {
        $this->sync($this->event('NON_RENEWING_PURCHASE', $this->makeBillable(), [
            'product_id' => 'starter_unlock',
            'expiration_at_ms' => null,
        ]));

        $this->assertSame(ProductType::NON_CONSUMABLE, $this->onlyTransaction()->type);
    }

    public function test_a_customer_support_cancellation_is_a_refund(): void
    {
        $this->sync($this->event('CANCELLATION', $this->makeBillable(), [
            'cancel_reason' => 'CUSTOMER_SUPPORT',
            'transaction_id' => '100000000000002',
            'price' => -9.99,
            'price_in_purchased_currency' => -9.99,
        ]));

        $transaction = $this->onlyTransaction();
        $this->assertTrue($transaction->isRefund());
        $this->assertSame($this->now()->getTimestampMs(), $transaction->refundedAt?->getTimestampMs());
        $this->assertSame($this->purchasedAt()->getTimestampMs(), $transaction->purchasedAt->getTimestampMs());
        $this->assertSame('100000000000002', $transaction->transactionId);
        $this->assertSame(999, $transaction->priceMinor);
        $this->assertSame(ProductType::SUBSCRIPTION, $transaction->type);
    }

    public function test_a_refund_whose_price_is_unknown_is_still_recorded(): void
    {
        $this->sync($this->event('CANCELLATION', $this->makeBillable(), [
            'cancel_reason' => 'CUSTOMER_SUPPORT',
            'price' => null,
            'price_in_purchased_currency' => null,
        ]));

        $this->assertTrue($this->onlyTransaction()->isRefund());
        $this->assertNull($this->onlyTransaction()->priceMinor);
    }

    public function test_a_negative_price_makes_a_cancellation_a_refund_whatever_its_reason(): void
    {
        $this->sync($this->event('CANCELLATION', $this->makeBillable(), [
            'cancel_reason' => 'DEVELOPER_INITIATED',
            'price' => -9.99,
            'price_in_purchased_currency' => -9.99,
        ]));

        $this->assertTrue($this->onlyTransaction()->isRefund());
    }

    public function test_the_refund_of_a_one_off_purchase_is_recorded_as_a_consumable(): void
    {
        $this->sync($this->event('CANCELLATION', $this->makeBillable(), [
            'cancel_reason' => 'CUSTOMER_SUPPORT',
            'product_id' => '2100_tokens',
            'expiration_at_ms' => null,
            'price_in_purchased_currency' => -9.99,
        ]));

        $this->assertSame(ProductType::CONSUMABLE, $this->onlyTransaction()->type);
    }

    #[DataProvider('quantities')]
    public function test_only_a_positive_whole_quantity_is_carried(mixed $quantity, ?int $expected): void
    {
        $this->sync($this->event('NON_RENEWING_PURCHASE', $this->makeBillable(), [
            'product_id' => '2100_tokens',
            'expiration_at_ms' => null,
            'quantity' => $quantity,
        ]));

        $this->assertSame($expected, $this->onlyTransaction()->quantity);
    }

    /**
     * @return array<string, array{mixed, int|null}>
     */
    public static function quantities(): array
    {
        return [
            'several' => [3, 3],
            'not said' => [null, null],
            'zero' => [0, null],
            'negative' => [-1, null],
            'a string' => ['3', null],
        ];
    }

    /**
     * A recorder that cannot be built fails the deliveries it was needed for
     * and no other: a transfer has no transaction to hand over.
     */
    public function test_a_recorder_that_cannot_be_built_does_not_stop_a_transfer(): void
    {
        $this->app->offsetUnset(RecordsStoreTransaction::class);
        $this->app->bind(
            RecordsStoreTransaction::class,
            fn (): never => throw new RuntimeException('The recorder cannot be built.'),
        );
        $billable = $this->makeBillable();

        $this->sync([
            'id' => (string) Str::uuid(),
            'type' => 'TRANSFER',
            'transferred_to' => [(string) $billable->getKey()],
            'transferred_from' => [],
            'event_timestamp_ms' => $this->now()->getTimestampMs(),
            'store' => 'APP_STORE',
            'environment' => 'PRODUCTION',
        ]);

        $this->assertSame('pro', $billable->refresh()->getAttribute('plan'));
    }

    public function test_a_recorder_that_cannot_be_built_does_not_stop_an_operators_re_read(): void
    {
        $this->app->offsetUnset(RecordsStoreTransaction::class);
        $this->app->bind(
            RecordsStoreTransaction::class,
            fn (): never => throw new RuntimeException('The recorder cannot be built.'),
        );
        $billable = $this->makeBillable();
        $this->fakeSubscriber($billable);

        dispatch_sync(new SyncRevenueCatEntitlement($this->event('RENEWAL', $billable), BillingSource::ADMIN));

        $this->assertSame('pro', $billable->refresh()->getAttribute('plan'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('eventsThatMovedNoMoney')]
    public function test_an_event_that_moved_no_money_is_not_recorded(string $type, array $overrides): void
    {
        $billable = $this->makeBillable();

        $this->sync($this->event($type, $billable, $overrides));

        $this->assertSame([], $this->ledger->transactions);
        $this->assertSame('pro', $billable->refresh()->getAttribute('plan'), 'The entitlement still has to land.');
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function eventsThatMovedNoMoney(): array
    {
        $free = [
            'price' => 0.0,
            'price_in_purchased_currency' => 0.0,
        ];

        return [
            'a free trial' => ['INITIAL_PURCHASE', ['period_type' => 'TRIAL', ...$free]],
            'a trial with no price' => [
                'INITIAL_PURCHASE',
                ['period_type' => 'TRIAL', 'price' => null, 'price_in_purchased_currency' => null],
            ],
            'a free offer' => ['INITIAL_PURCHASE', ['offer_code' => 'free_month', ...$free]],
            'a family member' => ['INITIAL_PURCHASE', ['is_family_share' => true]],
            'an announced product change' => ['PRODUCT_CHANGE', ['new_product_id' => 'other', ...$free]],
            'a product change with a price' => ['PRODUCT_CHANGE', ['new_product_id' => 'other']],
            'auto-renew switched off' => ['CANCELLATION', ['cancel_reason' => 'UNSUBSCRIBE', ...$free]],
            'a failed charge' => ['CANCELLATION', ['cancel_reason' => 'BILLING_ERROR', ...$free]],
            'a reversed refund' => ['REFUND_REVERSED', []],
            'an expiration' => ['EXPIRATION', ['expiration_reason' => 'CUSTOMER_SUPPORT']],
            'another rail' => ['RENEWAL', ['store' => 'STRIPE']],
        ];
    }

    #[DataProvider('prices')]
    public function test_a_price_is_carried_in_the_minor_unit_of_its_currency(
        mixed $price,
        mixed $currency,
        ?int $minor,
        ?string $code,
    ): void {
        $this->sync($this->event('RENEWAL', $this->makeBillable(), [
            'price' => 5.49,
            'price_in_purchased_currency' => $price,
            'currency' => $currency,
        ]));

        $this->assertSame($minor, $this->onlyTransaction()->priceMinor);
        $this->assertSame($code, $this->onlyTransaction()->currency);
    }

    /**
     * @return array<string, array{mixed, mixed, int|null, string|null}>
     */
    public static function prices(): array
    {
        return [
            'two decimals' => [32.99, 'CAD', 3299, 'CAD'],
            'two decimals below the float' => [1.15, 'usd', 115, 'USD'],
            'no decimals' => [1500, 'JPY', 1500, 'JPY'],
            'three decimals' => [1.005, 'KWD', 1005, 'KWD'],
            'no price in the purchase currency' => [null, 'EUR', null, null],
            'no currency' => [9.99, null, null, null],
        ];
    }

    /**
     * The entitlement is written before the recorder runs, so an application's
     * broken table costs nobody a tier, and the retry reaches the recorder.
     */
    public function test_a_failing_recorder_keeps_the_entitlement_and_is_reached_again_by_the_retry(): void
    {
        $billable = $this->makeBillable();
        $event = $this->event('INITIAL_PURCHASE', $billable);
        $this->ledger->failures = 1;
        $this->fakeSubscriber($billable);

        config(['queue.default' => 'database']);
        dispatch(new SyncRevenueCatEntitlement($event));

        $this->work();

        $this->assertSame('pro', $billable->refresh()->getAttribute('plan'), 'The recorder cost the entitlement.');
        $this->assertSame([], $this->ledger->transactions);
        $this->assertSame(1, DB::table('jobs')->count(), 'The job was not released for a retry.');

        DB::table('jobs')->update(['available_at' => 0]);
        $this->work();

        $this->assertSame($event['transaction_id'], $this->onlyTransaction()->transactionId);
        $this->assertSame('pro', $billable->refresh()->getAttribute('plan'));
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_a_failing_recorder_fails_the_job(): void
    {
        $this->ledger->failures = 1;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The purchase table is unreachable.');

        $this->sync($this->event('RENEWAL', $this->makeBillable()));
    }

    public function test_a_failing_recorder_still_leaves_the_row_on_the_sales_record(): void
    {
        $this->recordSales();
        $this->ledger->failures = 1;

        try {
            $this->sync($this->event('RENEWAL', $this->makeBillable()));
            $this->fail('The recorder was expected to fail the job.');
        } catch (RuntimeException) {
            $this->assertSame(BillingSaleKind::RENEWAL, $this->onlySale()->kind);
        }
    }

    /**
     * An event the entitlement refuses as stale is a real purchase all the same.
     */
    public function test_a_late_event_is_recorded_although_its_entitlement_write_is_dropped(): void
    {
        $billable = $this->makeBillable([
            'plan' => 'pro',
            'plan_status' => 'active',
            'plan_provider' => BillingProvider::APP_STORE->value,
            'plan_source_event_at' => $this->now()->addDay(),
        ]);

        $this->sync($this->event('RENEWAL', $billable));

        $this->onlyTransaction();
    }

    public function test_the_billable_is_resolved_through_the_alias_as_the_entitlement_is(): void
    {
        $billable = $this->makeBillable();
        $anonymous = '$RCAnonymousID:12345678123412341234123456789123';

        $this->sync(
            $this->event('RENEWAL', $billable, [
                'app_user_id' => $anonymous,
                'aliases' => [$anonymous, (string) $billable->getKey()],
            ]),
        );

        $this->assertTrue($billable->is($this->onlyTransaction()->billable));
    }

    public function test_an_unknown_billable_records_nothing(): void
    {
        $this->sync($this->event('RENEWAL', $this->makeBillable(), ['app_user_id' => (string) Str::uuid()]));

        $this->assertSame([], $this->ledger->transactions);
    }

    public function test_a_sandbox_purchase_is_recorded_only_for_a_billable_the_sandbox_rule_accepts(): void
    {
        $listed = $this->makeBillable();
        config(['magic-starter.billing.revenuecat.sandbox_app_user_ids' => [(string) $listed->getKey()]]);

        $this->sync($this->event('RENEWAL', $this->makeBillable(), ['environment' => 'SANDBOX']));
        $this->assertSame([], $this->ledger->transactions);

        $this->sync($this->event('RENEWAL', $listed, ['environment' => 'SANDBOX']));
        $this->assertTrue($this->onlyTransaction()->sandbox);
    }

    /**
     * Without the store's id the purchase cannot be told from another one, so
     * recording it would double it on the next delivery.
     */
    public function test_a_purchase_without_a_transaction_id_is_logged_and_not_recorded(): void
    {
        Log::spy();

        $this->sync($this->event('RENEWAL', $this->makeBillable(), ['transaction_id' => null]));

        $this->assertSame([], $this->ledger->transactions);
        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message, array $context): bool => $context['reason'] === 'unrecordable_transaction'
                && $context['missing'] === ['transaction_id']);
    }

    public function test_the_default_recorder_reads_no_transaction_and_logs_nothing(): void
    {
        $this->app->instance(RecordsStoreTransaction::class, new DiscardStoreTransaction);
        Log::spy();

        $this->sync($this->event('RENEWAL', $this->makeBillable(), ['transaction_id' => null]));

        Log::shouldNotHaveReceived('warning');
    }

    /**
     * An operator's re-read runs inside the operator's own transaction, which a
     * failed insert of the application's would abort.
     */
    public function test_an_operators_re_read_records_nothing(): void
    {
        $billable = $this->makeBillable();
        $this->fakeSubscriber($billable);

        dispatch_sync(new SyncRevenueCatEntitlement($this->event('RENEWAL', $billable), BillingSource::ADMIN));

        $this->assertSame([], $this->ledger->transactions);
        $this->assertSame('pro', $billable->refresh()->getAttribute('plan'));
    }

    // -------------------------------------------------------------------------
    // The package's own sales record
    // -------------------------------------------------------------------------

    public function test_a_delivery_that_comes_twice_leaves_one_row_with_everything_it_says(): void
    {
        $this->recordSales();
        $billable = $this->makeBillable();
        $event = $this->event('INITIAL_PURCHASE', $billable, [
            'id' => 'event-1',
            'tax_percentage' => 0.19,
            'commission_percentage' => 0.15,
        ]);

        $this->sync($event);
        $this->sync($event);

        $sale = $this->onlySale();
        $this->assertSame('app_store:purchase:100000000000002', $sale->record_key);
        $this->assertTrue($billable->is($sale->billable));
        $this->assertSame(BillingProvider::APP_STORE, $sale->provider);
        $this->assertSame(BillingSaleKind::FIRST_PURCHASE, $sale->kind);
        $this->assertSame(self::SUBSCRIPTION, $sale->product_id);
        $this->assertSame('pro_monthly', $sale->product_key);
        $this->assertSame(999, $sale->gross_minor);
        $this->assertSame('EUR', $sale->currency);
        $this->assertNull($sale->tax_minor);
        $this->assertSame(0.19, $sale->tax_share);
        $this->assertSame(0.15, $sale->commission_share);
        $this->assertFalse($sale->sandbox);
        $this->assertTrue($this->purchasedAt()->equalTo($sale->occurred_at));
        $this->assertSame('100000000000002', $sale->transaction_id);
        $this->assertSame('event-1', $sale->event_id);
    }

    public function test_a_refund_that_comes_before_its_purchase_is_a_row_of_its_own(): void
    {
        $this->recordSales();
        $billable = $this->makeBillable();

        $this->sync($this->event('CANCELLATION', $billable, ['cancel_reason' => 'CUSTOMER_SUPPORT']));
        $this->sync($this->event('INITIAL_PURCHASE', $billable));

        $kinds = BillingSale::query()->orderBy('record_key')->pluck('kind')->all();
        $this->assertSame([BillingSaleKind::FIRST_PURCHASE, BillingSaleKind::REFUND], $kinds);
        $refund = BillingSale::query()->where('record_key', 'app_store:refund:100000000000002')->sole();
        $this->assertSame(999, $refund->gross_minor);
        $this->assertTrue($this->now()->equalTo($refund->occurred_at));
    }

    public function test_a_null_price_never_overwrites_a_known_one(): void
    {
        $this->recordSales();
        $billable = $this->makeBillable();
        $unpriced = ['price' => null, 'price_in_purchased_currency' => null, 'currency' => null];

        $this->sync($this->event('RENEWAL', $billable, $unpriced));
        $this->assertNull($this->onlySale()->gross_minor);
        $this->assertNull($this->onlySale()->currency);

        $this->sync($this->event('RENEWAL', $billable));
        $this->sync($this->event('RENEWAL', $billable, $unpriced));

        $sale = $this->onlySale();
        $this->assertSame(999, $sale->gross_minor);
        $this->assertSame('EUR', $sale->currency);
        $this->assertSame(BillingSaleKind::RENEWAL, $sale->kind);
    }

    public function test_the_billable_a_transaction_was_first_recorded_for_stays(): void
    {
        $this->recordSales();
        $first = $this->makeBillable();
        $second = $this->makeBillable();

        $this->sync($this->event('INITIAL_PURCHASE', $first));
        $this->sync($this->event('CANCELLATION', $second, ['cancel_reason' => 'CUSTOMER_SUPPORT']));

        $this->assertSame(
            [(string) $first->getKey()],
            BillingSale::query()->pluck('billable_id')->unique()->values()->all(),
        );
    }

    public function test_a_sandbox_purchase_is_in_the_record_only_where_sandbox_counts_and_says_so(): void
    {
        $this->recordSales();
        $billable = $this->makeBillable();
        $event = $this->event('INITIAL_PURCHASE', $billable, ['environment' => 'SANDBOX']);

        $this->sync($event);
        $this->assertSame(0, BillingSale::query()->count());

        config()->set('magic-starter.billing.revenuecat.accept_sandbox', true);
        $this->sync($event);

        $this->assertTrue($this->onlySale()->sandbox);
    }

    public function test_a_sweep_over_a_recorded_purchase_writes_no_second_row(): void
    {
        $this->recordSales();
        $billable = $this->makeBillable();
        $this->sync($this->event('NON_RENEWING_PURCHASE', $billable, [
            'product_id' => 'starter_unlock',
            'tax_percentage' => 0.2,
        ]));

        $this->fakeOneOffSubscriber('starter_unlock');
        dispatch_sync(new SyncRevenueCatEntitlement($this->sweepEvent($billable), BillingSource::RECONCILE));
        dispatch_sync(new SyncRevenueCatEntitlement($this->sweepEvent($billable), BillingSource::RECONCILE));

        $sale = $this->onlySale();
        $this->assertSame(BillingSaleKind::ONE_OFF_PURCHASE, $sale->kind);
        $this->assertSame(0.2, $sale->tax_share);
    }

    public function test_a_sweep_records_a_one_off_purchase_no_delivery_brought(): void
    {
        $this->recordSales();
        $this->app->bind(RecordsStoreTransaction::class, DiscardStoreTransaction::class);
        $billable = $this->makeBillable();

        $this->fakeOneOffSubscriber('starter_unlock');
        dispatch_sync(new SyncRevenueCatEntitlement($this->sweepEvent($billable), BillingSource::RECONCILE));

        $sale = $this->onlySale();
        $this->assertSame(BillingSaleKind::ONE_OFF_PURCHASE, $sale->kind);
        $this->assertSame(499, $sale->gross_minor);
        $this->assertNull($sale->event_id);
    }

    public function test_a_sweep_whose_row_cannot_be_written_still_hands_the_purchase_over(): void
    {
        $this->recordSales();
        $billable = $this->makeBillable();
        Schema::drop('billing_sales');
        Exceptions::fake();

        $this->fakeOneOffSubscriber('starter_unlock');
        dispatch_sync(new SyncRevenueCatEntitlement($this->sweepEvent($billable), BillingSource::RECONCILE));

        $this->assertCount(1, $this->ledger->transactions);
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_a_trial_is_recorded_without_an_amount_and_its_conversion_as_one(): void
    {
        $this->recordSales();
        $billable = $this->makeBillable();

        $this->sync($this->event('INITIAL_PURCHASE', $billable, [
            'period_type' => 'TRIAL',
            'price' => 0,
            'price_in_purchased_currency' => 0,
            'transaction_id' => 'trial-1',
        ]));
        $this->sync($this->event('RENEWAL', $billable, ['is_trial_conversion' => true]));

        $trial = BillingSale::query()->where('record_key', 'app_store:trial_started:trial-1')->sole();
        $this->assertSame(BillingSaleKind::TRIAL_STARTED, $trial->kind);
        $this->assertNull($trial->gross_minor);
        $this->assertNull($trial->currency);
        $converted = BillingSale::query()->where('record_key', 'app_store:purchase:100000000000002')->sole();
        $this->assertSame(BillingSaleKind::TRIAL_CONVERTED, $converted->kind);
        $this->assertSame(999, $converted->gross_minor);
        $this->assertTrue($this->ledger->transactions[0]->trialConversion);
    }

    public function test_auto_renew_switched_off_is_one_row_without_an_amount(): void
    {
        $this->recordSales();
        $billable = $this->makeBillable();
        $event = $this->event('CANCELLATION', $billable, [
            'cancel_reason' => 'UNSUBSCRIBE',
            'price' => 0,
            'price_in_purchased_currency' => 0,
        ]);

        $this->sync($event);
        $this->sync($event);

        $sale = $this->onlySale();
        $this->assertSame(BillingSaleKind::AUTO_RENEW_OFF, $sale->kind);
        $this->assertNull($sale->gross_minor);
        $this->assertTrue($this->now()->equalTo($sale->occurred_at));
        $this->assertSame([], $this->ledger->transactions);
    }

    public function test_a_cancellation_the_subscriber_did_not_choose_is_no_switch_off(): void
    {
        $this->recordSales();
        $billable = $this->makeBillable();

        foreach (['BILLING_ERROR', 'DEVELOPER_INITIATED', 'PRICE_INCREASE', 'UNKNOWN'] as $reason) {
            $this->sync($this->event('CANCELLATION', $billable, ['cancel_reason' => $reason, 'price' => 0]));
        }

        $this->assertSame(0, BillingSale::query()->count());
    }

    public function test_the_record_leaves_out_a_family_share_and_another_rails_sale(): void
    {
        $this->recordSales();
        $billable = $this->makeBillable();

        $this->sync($this->event('INITIAL_PURCHASE', $billable, ['is_family_share' => true]));
        $this->sync($this->event('INITIAL_PURCHASE', $billable, ['store' => 'STRIPE']));

        $this->assertSame(0, BillingSale::query()->count());
    }

    public function test_an_operators_re_read_writes_no_row(): void
    {
        $this->recordSales();
        $billable = $this->makeBillable();
        $this->fakeSubscriber($billable);

        dispatch_sync(new SyncRevenueCatEntitlement($this->event('RENEWAL', $billable), BillingSource::ADMIN));

        $this->assertSame(0, BillingSale::query()->count());
    }

    public function test_the_apps_recorder_is_called_the_same_way_with_the_feature_off_and_on(): void
    {
        $billable = $this->makeBillable();
        $event = $this->event('INITIAL_PURCHASE', $billable, ['id' => 'event-1']);

        $this->sync($event);
        $this->assertSame(0, BillingSale::query()->count());

        $this->recordSales();
        $this->sync($event);

        $this->assertCount(2, $this->ledger->transactions);
        $handed = array_map(
            static fn (StoreTransaction $transaction): array => [
                ...get_object_vars($transaction),
                'billable' => $transaction->billable->getKey(),
            ],
            $this->ledger->transactions,
        );
        $this->assertEquals($handed[0], $handed[1]);
        $this->assertSame(1, BillingSale::query()->count());
    }

    public function test_the_default_recorder_does_not_keep_the_record_from_being_written(): void
    {
        $this->recordSales();
        $this->app->bind(RecordsStoreTransaction::class, DiscardStoreTransaction::class);
        $billable = $this->makeBillable();

        $this->sync($this->event('INITIAL_PURCHASE', $billable));

        $this->assertSame(1, BillingSale::query()->count());
    }

    public function test_a_deleted_account_leaves_its_rows_readable_as_a_key_only(): void
    {
        $this->recordSales();
        $billable = $this->makeBillable();
        $key = (string) $billable->getKey();
        $this->sync($this->event('INITIAL_PURCHASE', $billable));

        $billable->delete();
        $this->sync($this->event('CANCELLATION', $billable, ['cancel_reason' => 'CUSTOMER_SUPPORT']));

        $sale = $this->onlySale();
        $this->assertSame($key, $sale->billable_id);
        $this->assertNull($sale->billable);
        $this->assertStringNotContainsString($billable->email, (string) $sale->toJson());
    }

    /**
     * Run one event the way the queue does, against a live subscription unless
     * the scenario names another read.
     *
     * @param  array<string, mixed>  $event
     * @param  array<string, array<string, mixed>>|null  $subscriptions
     */
    protected function sync(array $event, ?array $subscriptions = null): void
    {
        $this->fakeSubscriber(null, $subscriptions);

        dispatch_sync(new SyncRevenueCatEntitlement($event));
    }

    /**
     * @param  array<string, array<string, mixed>>|null  $subscriptions
     */
    protected function fakeSubscriber(?ConcreteUser $billable, ?array $subscriptions = null): void
    {
        $path = $billable === null ? '*' : '/subscribers/' . $billable->getKey();

        Http::fake([
            '*' . $path => Http::response([
                'subscriber' => [
                    'subscriptions' => $subscriptions ?? [
                        self::SUBSCRIPTION => [
                            'expires_date' => $this->now()->addMonth()->toIso8601ZuluString(),
                            'purchase_date' => $this->purchasedAt()->toIso8601ZuluString(),
                            'unsubscribe_detected_at' => null,
                            'is_sandbox' => false,
                            'store' => 'app_store',
                            'period_type' => 'normal',
                        ],
                    ],
                    'non_subscriptions' => [],
                ],
            ]),
        ]);
    }

    protected function work(): void
    {
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--queue' => SyncRevenueCatEntitlement::QUEUE,
        ])->assertExitCode(0);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function event(string $type, ConcreteUser $billable, array $overrides = []): array
    {
        return [
            'id' => (string) Str::uuid(),
            'type' => $type,
            'app_user_id' => (string) $billable->getKey(),
            'event_timestamp_ms' => $this->now()->getTimestampMs(),
            'store' => 'APP_STORE',
            'environment' => 'PRODUCTION',
            'product_id' => self::SUBSCRIPTION,
            'period_type' => 'NORMAL',
            'purchased_at_ms' => $this->purchasedAt()->getTimestampMs(),
            'expiration_at_ms' => $this->now()->addMonth()->getTimestampMs(),
            'transaction_id' => '100000000000002',
            'original_transaction_id' => '100000000000000',
            'is_family_share' => false,
            'currency' => 'EUR',
            'price' => 10.85,
            'price_in_purchased_currency' => 9.99,
            ...$overrides,
        ];
    }

    protected function recordSales(): void
    {
        config()->set('magic-starter.features', [Features::billing(), Features::salesRecord()]);
    }

    protected function onlySale(): BillingSale
    {
        return BillingSale::query()->sole();
    }

    protected function fakeOneOffSubscriber(string $productId): void
    {
        // A fresh factory, or the subscription the earlier fake answered would win.
        Http::swap(new Factory);
        Http::fake([
            '*' => Http::response([
                'subscriber' => [
                    'subscriptions' => [],
                    'non_subscriptions' => [
                        $productId => [
                            [
                                'store' => 'app_store',
                                'store_transaction_id' => '100000000000002',
                                'purchase_date' => $this->purchasedAt()->toIso8601ZuluString(),
                                'is_sandbox' => false,
                                'price' => ['amount' => 4.99, 'currency' => 'EUR'],
                            ],
                        ],
                    ],
                ],
            ]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function sweepEvent(ConcreteUser $billable): array
    {
        return [
            'id' => 'reconcile',
            'type' => 'RECONCILE',
            'app_user_id' => (string) $billable->getKey(),
            'event_timestamp_ms' => $this->now()->getTimestampMs(),
        ];
    }

    protected function onlyTransaction(): StoreTransaction
    {
        $this->assertCount(1, $this->ledger->transactions);

        return $this->ledger->transactions[0];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function makeBillable(array $attributes = []): ConcreteUser
    {
        return ConcreteUser::query()->create([
            'name' => 'Payer',
            'email' => 'payer-' . Str::random(8) . '@example.test',
            'password' => 'secret',
            ...$attributes,
        ]);
    }

    protected function now(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-08-22 12:05:00');
    }

    protected function purchasedAt(): CarbonImmutable
    {
        return $this->now()->subMinutes(5);
    }
}
