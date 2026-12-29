<?php

namespace AnilcanCakir\MagicStarter\Tests\Http\Controllers;

use AnilcanCakir\MagicStarter\Enums\BillingEventType;
use AnilcanCakir\MagicStarter\Enums\BillingProvider;
use AnilcanCakir\MagicStarter\Enums\BillingSaleKind;
use AnilcanCakir\MagicStarter\Enums\BillingSource;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Models\BillingSale;
use AnilcanCakir\MagicStarter\Models\ProcessedWebhookEvent;
use AnilcanCakir\MagicStarter\Support\BillingEventRecorder;
use AnilcanCakir\MagicStarter\Support\SalesRecorder;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteUser;
use AnilcanCakir\MagicStarter\Tests\Support\StripeHttpStub;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use AnilcanCakir\MagicStarter\Traits\HasEntitlement;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Cashier\Billable;
use Laravel\Cashier\Cashier;
use RuntimeException;

/**
 * What the Stripe webhook leaves in the sales record: paid invoices, one-off Checkout payments and
 * refunds, each written once however often Stripe says it.
 */
class StripeSaleRecordTest extends TestCase
{
    protected const WEBHOOK_SECRET = 'whsec_sales_record';

    protected const CUSTOMER = 'cus_sales_record';

    protected const PAID_AT = 1_767_225_600;

    protected SalePayer $payer;

    protected StripeHttpStub $stripe;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        MagicStarter::reset();

        $app['config']->set([
            'database.default' => 'testing',
            'database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'magic-starter.features' => [Features::billing(), Features::salesRecord()],
            'magic-starter.billing.billable' => 'user',
            'magic-starter.models.user' => SalePayer::class,
            'auth.providers.users.model' => SalePayer::class,
            'magic-starter.billing.tier_order' => ['free', 'pro'],
            'magic-starter.billing.products' => [
                'pro_monthly' => [
                    'type' => 'subscription',
                    'tier' => 'pro',
                    'cycle' => 'monthly',
                    'refs' => ['stripe_price' => 'price_pro'],
                ],
            ],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        MagicStarter::reset();
        config(['cashier.webhook.secret' => self::WEBHOOK_SECRET, 'cashier.secret' => 'sk_test_sales']);
        (new MagicStarterServiceProvider($this->app))->register();
        $this->stripe = StripeHttpStub::install();

        foreach ([
            'create_users_table.php',
            'add_cashier_customer_columns_to_billable_table.php',
            'add_entitlement_provenance_to_billable_table.php',
            'add_billing_currency_to_billable_table.php',
            'create_subscriptions_table.php',
            'create_subscription_items_table.php',
            'create_processed_webhook_events_table.php',
            'create_billing_trials_table.php',
            'create_billing_events_table.php',
            'create_billing_sales_table.php',
        ] as $migration) {
            (require __DIR__ . '/../../../database/migrations/' . $migration)->up();
        }

        $this->payer = SalePayer::query()->create([
            'name' => 'Payer',
            'email' => 'payer@example.test',
            'password' => 'secret',
            'stripe_id' => self::CUSTOMER,
        ]);
    }

    protected function tearDown(): void
    {
        StripeHttpStub::uninstall();
        Cashier::useCustomerModel('App\\Models\\User');
        Cashier::$registersRoutes = true;
        MagicStarter::reset();

        parent::tearDown();
    }

    public function test_a_paid_invoice_is_recorded_with_its_tax(): void
    {
        $this->deliver('invoice.payment_succeeded', $this->invoice())->assertOk();

        $sale = BillingSale::query()->sole();
        $this->assertSame('stripe:purchase:in_1', $sale->record_key);
        $this->assertTrue($this->payer->is($sale->billable));
        $this->assertSame(BillingProvider::STRIPE, $sale->provider);
        $this->assertSame(BillingSaleKind::FIRST_PURCHASE, $sale->kind);
        $this->assertSame('price_pro', $sale->product_id);
        $this->assertSame('pro_monthly', $sale->product_key);
        $this->assertSame(1200, $sale->gross_minor);
        $this->assertSame('EUR', $sale->currency);
        $this->assertSame(200, $sale->tax_minor);
        $this->assertSame(0.166667, $sale->tax_share);
        $this->assertNull($sale->commission_share);
        $this->assertFalse($sale->sandbox);
        $this->assertSame(self::PAID_AT, $sale->occurred_at->getTimestamp());
        $this->assertSame('in_1', $sale->transaction_id);
        $this->assertStringStartsWith('evt_', (string) $sale->event_id);
    }

    public function test_a_cycle_invoice_is_a_renewal_and_is_written_once(): void
    {
        $invoice = $this->invoice(['billing_reason' => 'subscription_cycle', 'total_taxes' => []]);

        $this->deliver('invoice.payment_succeeded', $invoice);
        $this->deliver('invoice.payment_succeeded', $invoice);

        $sale = BillingSale::query()->sole();
        $this->assertSame(BillingSaleKind::RENEWAL, $sale->kind);
        $this->assertNull($sale->tax_minor);
        $this->assertNull($sale->tax_share);
    }

    public function test_an_invoice_that_charged_nothing_is_no_sale(): void
    {
        $this->deliver('invoice.payment_succeeded', $this->invoice(['amount_paid' => 0]));

        $this->assertSame(0, BillingSale::query()->count());
    }

    public function test_an_amount_is_stored_in_the_minor_unit_the_package_uses(): void
    {
        $this->deliver('invoice.payment_succeeded', $this->invoice([
            'id' => 'in_isk',
            'currency' => 'isk',
            'amount_paid' => 250000,
            'total' => 250000,
            'total_taxes' => [['amount' => 50000]],
        ]));

        $sale = BillingSale::query()->sole();
        $this->assertSame(2500, $sale->gross_minor);
        $this->assertSame(500, $sale->tax_minor);
    }

    public function test_a_test_mode_delivery_is_marked_as_sandbox(): void
    {
        $this->deliver('invoice.payment_succeeded', $this->invoice(), livemode: false);

        $this->assertTrue(BillingSale::query()->sole()->sandbox);
    }

    public function test_a_one_off_checkout_payment_is_recorded(): void
    {
        $this->deliver('checkout.session.completed', $this->checkoutSession())->assertOk();

        $sale = BillingSale::query()->sole();
        $this->assertSame('stripe:purchase:pi_1', $sale->record_key);
        $this->assertSame(BillingSaleKind::ONE_OFF_PURCHASE, $sale->kind);
        $this->assertSame(2400, $sale->gross_minor);
        $this->assertSame(400, $sale->tax_minor);
        $this->assertNull($sale->product_id);
    }

    public function test_a_delayed_payment_method_is_recorded_when_its_payment_arrives(): void
    {
        $this->deliver('checkout.session.completed', $this->checkoutSession(['payment_status' => 'unpaid']));
        $this->assertSame(0, BillingSale::query()->count());

        $this->deliver('checkout.session.async_payment_succeeded', $this->checkoutSession())->assertOk();

        $this->assertSame(1, BillingSale::query()->count());
    }

    public function test_a_subscription_checkout_is_left_to_the_invoice(): void
    {
        $this->deliver('checkout.session.completed', $this->checkoutSession(['mode' => 'subscription']));

        $this->assertSame(0, BillingSale::query()->count());
    }

    public function test_a_checkout_that_makes_an_invoice_is_one_sale_under_the_invoice(): void
    {
        $this->deliver('checkout.session.completed', $this->checkoutSession(['invoice' => 'in_1']));
        $this->assertSame('stripe:purchase:in_1', BillingSale::query()->sole()->record_key);

        // Stripe may or may not send the invoice's own event for it; either way it is one row.
        $this->deliver('invoice.payment_succeeded', $this->invoice(['billing_reason' => 'manual']));

        $sale = BillingSale::query()->sole();
        $this->assertSame(BillingSaleKind::ONE_OFF_PURCHASE, $sale->kind);
        $this->assertSame('price_pro', $sale->product_id);
    }

    public function test_the_tax_of_a_partly_paid_invoice_follows_what_was_paid(): void
    {
        $this->deliver('invoice.payment_succeeded', $this->invoice(['amount_paid' => 600]));

        $sale = BillingSale::query()->sole();
        $this->assertSame(600, $sale->gross_minor);
        $this->assertSame(100, $sale->tax_minor);
        $this->assertSame(0.166667, $sale->tax_share);
    }

    public function test_an_invoice_whose_tax_is_a_net_credit_keeps_no_tax(): void
    {
        // A mid-cycle change credits a taxed plan and charges an untaxed one.
        $this->deliver('invoice.payment_succeeded', $this->invoice(['total_taxes' => [['amount' => -200]]]))
            ->assertOk();

        $sale = BillingSale::query()->sole();
        $this->assertSame(1200, $sale->gross_minor);
        $this->assertNull($sale->tax_minor);
        $this->assertNull($sale->tax_share);
    }

    public function test_partial_refunds_are_rows_of_their_own(): void
    {
        $this->deliver('checkout.session.completed', $this->checkoutSession());
        $this->deliver('refund.created', $this->refund('re_1', 500));
        $this->deliver('refund.created', $this->refund('re_2', 300));
        $this->deliver('refund.updated', $this->refund('re_2', 300));

        $refunds = BillingSale::query()->where('kind', BillingSaleKind::REFUND)->orderBy('record_key')->get();
        $this->assertSame(['stripe:refund:re_1', 'stripe:refund:re_2'], $refunds->pluck('record_key')->all());
        $this->assertSame([500, 300], $refunds->pluck('gross_minor')->all());
        $this->assertSame(BillingSaleKind::REFUND, $refunds[0]->kind);
        $this->assertSame('pi_1', $refunds[0]->transaction_id);
        $this->assertTrue($this->payer->is($refunds[0]->billable));
        $this->assertSame([], $this->stripe->requests);
    }

    public function test_a_refund_counts_once_it_succeeds_and_not_after_it_fails(): void
    {
        $refunds = fn (): int => BillingSale::query()->where('kind', BillingSaleKind::REFUND)->count();
        $this->deliver('checkout.session.completed', $this->checkoutSession());

        $this->deliver('refund.created', $this->refund('re_1', 500, ['status' => 'pending']));
        $this->assertSame(0, $refunds());

        $this->deliver('refund.updated', $this->refund('re_1', 500));
        $this->assertSame(1, $refunds());

        $this->deliver('refund.failed', $this->refund('re_1', 500, ['status' => 'failed']))->assertOk();
        $this->assertSame(0, $refunds());
    }

    public function test_a_success_delivered_after_the_failure_does_not_bring_the_refund_back(): void
    {
        $this->deliver('checkout.session.completed', $this->checkoutSession());

        $this->deliver('refund.failed', $this->refund('re_1', 500, ['status' => 'failed']))->assertOk();
        $this->deliver('refund.created', $this->refund('re_1', 500))->assertOk();

        $this->assertSame(0, BillingSale::query()->where('kind', BillingSaleKind::REFUND)->count());
    }

    public function test_a_refund_made_outside_the_panel_names_the_invoice_it_returns_money_from(): void
    {
        $this->deliver('invoice.payment_succeeded', $this->invoice());
        $this->payer->delete();
        $this->stripe->answer($this->list([['id' => 'inpay_1', 'object' => 'invoice_payment', 'invoice' => 'in_1']]));

        $this->deliver('refund.created', $this->refund('re_1', 500))->assertOk();

        $refund = BillingSale::query()->where('kind', BillingSaleKind::REFUND)->sole();
        $this->assertSame('in_1', $refund->transaction_id);
        $this->assertSame((string) $this->payer->getKey(), $refund->billable_id);
        $this->assertSame(
            ['type' => 'payment_intent', 'payment_intent' => 'pi_1'],
            $this->stripe->requestsTo('get', '/v1/invoice_payments')[0]['params']['payment'],
        );
    }

    public function test_an_invoice_number_of_the_application_is_not_taken_for_the_sale(): void
    {
        $this->deliver('checkout.session.completed', $this->checkoutSession());

        $this->deliver('refund.created', $this->refund('re_1', 500, ['metadata' => ['invoice' => 'INV-1042']]))
            ->assertOk();

        $refund = BillingSale::query()->where('kind', BillingSaleKind::REFUND)->sole();
        $this->assertSame('pi_1', $refund->transaction_id);
    }

    public function test_a_refund_that_arrives_before_its_checkout_sale_is_recorded(): void
    {
        $this->stripe
            ->answer($this->list([]))
            ->answer($this->list([['id' => 'cs_1', 'object' => 'checkout.session', 'mode' => 'payment']]))
            ->answer($this->paymentIntent());

        $this->deliver('refund.created', $this->refund('re_1', 500))->assertOk();

        $sale = BillingSale::query()->sole();
        $this->assertSame('pi_1', $sale->transaction_id);
        $this->assertTrue($this->payer->is($sale->billable));
    }

    /**
     * Before API 2026-07-29 a refund names no customer, so a refund with no row to take the billable from
     * reads it off the payment intent.
     */
    public function test_a_refund_of_a_sale_from_before_the_record_reads_its_customer_from_stripe(): void
    {
        $this->stripe->answer($this->paymentIntent());

        $this->deliver('refund.created', $this->refund('re_1', 500, ['metadata' => ['invoice' => 'in_old']]));

        $sale = BillingSale::query()->sole();
        $this->assertSame('in_old', $sale->transaction_id);
        $this->assertTrue($this->payer->is($sale->billable));
        $this->assertCount(1, $this->stripe->requestsTo('get', '/v1/payment_intents/pi_1'));
    }

    public function test_a_refund_that_names_its_customer_needs_no_read_for_it(): void
    {
        $this->deliver('refund.created', $this->refund('re_1', 500, [
            'customer' => self::CUSTOMER,
            'metadata' => ['invoice' => 'in_old'],
        ]));

        $this->assertTrue($this->payer->is(BillingSale::query()->sole()->billable));
        $this->assertSame([], $this->stripe->requests);
    }

    public function test_a_refund_of_a_payment_that_is_no_recorded_sale_is_not_recorded(): void
    {
        // A charge the application made itself: no invoice and no Checkout session.
        $this->stripe->answer($this->list([]))->answer($this->list([]));

        $this->deliver('refund.created', $this->refund('re_1', 500))->assertOk();

        $this->assertSame(0, BillingSale::query()->count());
    }

    public function test_money_of_somebody_the_application_does_not_bill_is_not_recorded(): void
    {
        $stranger = ['customer' => 'cus_stranger'];
        $this->stripe->answer([...$this->paymentIntent(), ...$stranger]);

        $this->deliver('invoice.payment_succeeded', $this->invoice($stranger))->assertOk();
        $this->deliver('checkout.session.completed', $this->checkoutSession($stranger))->assertOk();
        $this->deliver('refund.created', $this->refund('re_1', 500, ['metadata' => ['invoice' => 'in_x']]))
            ->assertOk();

        $this->assertSame(0, BillingSale::query()->count());
    }

    public function test_a_refund_that_names_no_refund_or_payment_writes_nothing(): void
    {
        $this->deliver('refund.created', [...$this->refund('re_1', 500), 'id' => null])->assertOk();
        $this->deliver('refund.created', $this->refund('re_2', 500, ['payment_intent' => null]))->assertOk();

        $this->assertSame(0, BillingSale::query()->count());
        $this->assertSame([], $this->stripe->requests);
    }

    public function test_an_ariary_amount_is_stored_with_the_decimals_the_package_counts(): void
    {
        $this->deliver('checkout.session.completed', $this->checkoutSession([
            'currency' => 'mga',
            'amount_total' => 5000,
            'total_details' => ['amount_tax' => 0],
        ]));

        $this->assertSame(500000, BillingSale::query()->sole()->gross_minor);
    }

    public function test_a_failed_write_keeps_its_amount_out_of_the_exception(): void
    {
        Schema::table('billing_sales', static fn ($table) => $table->dropColumn('tax_share'));

        try {
            app(SalesRecorder::class)->record(
                kind: BillingSaleKind::ONE_OFF_PURCHASE,
                billable: $this->payer,
                provider: BillingProvider::STRIPE,
                transactionId: 'pi_1',
                occurredAt: CarbonImmutable::now(),
                sandbox: false,
                grossMinor: 987654,
                currency: 'EUR',
            );
            $this->fail('The write was expected to fail.');
        } catch (RuntimeException $exception) {
            // The message and its chain are what a log writes; argument traces are PHP's own setting.
            $this->assertStringNotContainsString('987654', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }

    public function test_a_refund_made_from_the_panel_is_counted_once(): void
    {
        $this->deliver('invoice.payment_succeeded', $this->invoice());
        app(BillingEventRecorder::class)->record(
            BillingEventType::INVOICE_REFUNDED,
            BillingSource::ADMIN,
            $this->payer,
            provider: BillingProvider::STRIPE,
            externalId: 're_panel',
        );
        $refund = $this->refund('re_panel', 1200, ['metadata' => ['invoice' => 'in_1']]);

        $this->deliver('refund.created', $refund);
        $this->deliver('refund.updated', $refund);

        $refunds = BillingSale::query()->where('kind', BillingSaleKind::REFUND)->get();
        $this->assertCount(1, $refunds);
        $this->assertSame('in_1', $refunds[0]->transaction_id);
    }

    public function test_a_deleted_account_keeps_its_rows_without_staying_readable(): void
    {
        $this->deliver('invoice.payment_succeeded', $this->invoice());
        $this->payer->delete();

        $sale = BillingSale::query()->sole();
        $this->assertNull($sale->billable);
        $this->assertStringNotContainsString('payer@example.test', (string) $sale->toJson());
    }

    public function test_with_the_feature_off_nothing_is_written(): void
    {
        config()->set('magic-starter.features', [Features::billing()]);

        $this->deliver('invoice.payment_succeeded', $this->invoice())->assertOk();
        $this->deliver('checkout.session.async_payment_succeeded', $this->checkoutSession())->assertOk();
        $this->deliver('refund.created', $this->refund('re_1', 500))->assertOk();

        $this->assertSame(0, BillingSale::query()->count());
        $this->assertSame(
            ['invoice.payment_succeeded'],
            ProcessedWebhookEvent::query()->pluck('type')->all(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentIntent(): array
    {
        return ['id' => 'pi_1', 'object' => 'payment_intent', 'customer' => self::CUSTOMER];
    }

    /**
     * A Stripe list answer.
     *
     * @param  list<array<string, mixed>>  $data
     * @return array<string, mixed>
     */
    private function list(array $data): array
    {
        return ['object' => 'list', 'data' => $data, 'has_more' => false, 'url' => '/v1/list'];
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function deliver(string $type, array $object, bool $livemode = true): TestResponse
    {
        static $sequence = 0;

        $payload = (string) json_encode([
            'id' => 'evt_sale_' . ++$sequence,
            'type' => $type,
            'created' => self::PAID_AT,
            'livemode' => $livemode,
            'data' => ['object' => $object],
        ]);
        $timestamp = CarbonImmutable::now()->getTimestamp();
        $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", self::WEBHOOK_SECRET);

        return $this->call('POST', 'stripe/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ], $payload);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function invoice(array $overrides = []): array
    {
        return [
            'id' => 'in_1',
            'customer' => self::CUSTOMER,
            'billing_reason' => 'subscription_create',
            'currency' => 'eur',
            'amount_paid' => 1200,
            'total' => 1200,
            'total_taxes' => [['amount' => 200]],
            'status_transitions' => ['paid_at' => self::PAID_AT],
            'lines' => ['data' => [['amount' => 1200, 'pricing' => ['price_details' => ['price' => 'price_pro']]]]],
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function checkoutSession(array $overrides = []): array
    {
        return [
            'id' => 'cs_1',
            'customer' => self::CUSTOMER,
            'mode' => 'payment',
            'payment_status' => 'paid',
            'payment_intent' => 'pi_1',
            'invoice' => null,
            'currency' => 'eur',
            'amount_total' => 2400,
            'total_details' => ['amount_tax' => 400],
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function refund(string $id, int $amount, array $overrides = []): array
    {
        return [
            'id' => $id,
            'amount' => $amount,
            'currency' => 'eur',
            'status' => 'succeeded',
            'payment_intent' => 'pi_1',
            'created' => self::PAID_AT,
            'metadata' => [],
            ...$overrides,
        ];
    }
}

/**
 * The billable the webhook resolves.
 */
class SalePayer extends ConcreteUser
{
    use Billable;
    use HasEntitlement;

    protected $table = 'users';
}
