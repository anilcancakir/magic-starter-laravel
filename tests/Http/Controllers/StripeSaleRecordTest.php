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
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteUser;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use AnilcanCakir\MagicStarter\Traits\HasEntitlement;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Laravel\Cashier\Billable;
use Laravel\Cashier\Cashier;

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
        config(['cashier.webhook.secret' => self::WEBHOOK_SECRET]);
        (new MagicStarterServiceProvider($this->app))->register();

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

    public function test_a_subscription_checkout_or_one_with_an_invoice_is_left_to_the_invoice(): void
    {
        $this->deliver('checkout.session.completed', $this->checkoutSession(['mode' => 'subscription']));
        $this->deliver('checkout.session.completed', $this->checkoutSession(['invoice' => 'in_9']));

        $this->assertSame(0, BillingSale::query()->count());
    }

    public function test_partial_refunds_are_rows_of_their_own(): void
    {
        $this->deliver('refund.created', $this->refund('re_1', 500));
        $this->deliver('refund.created', $this->refund('re_2', 300));
        $this->deliver('refund.updated', $this->refund('re_2', 300));

        $refunds = BillingSale::query()->orderBy('record_key')->get();
        $this->assertSame(['stripe:refund:re_1', 'stripe:refund:re_2'], $refunds->pluck('record_key')->all());
        $this->assertSame([500, 300], $refunds->pluck('gross_minor')->all());
        $this->assertSame(BillingSaleKind::REFUND, $refunds[0]->kind);
        $this->assertSame('pi_1', $refunds[0]->transaction_id);
        $this->assertTrue($this->payer->is($refunds[0]->billable));
    }

    public function test_a_refund_counts_once_it_succeeds_and_not_after_it_fails(): void
    {
        $this->deliver('refund.created', $this->refund('re_1', 500, ['status' => 'pending']));
        $this->assertSame(0, BillingSale::query()->count());

        $this->deliver('refund.updated', $this->refund('re_1', 500));
        $this->assertSame(1, BillingSale::query()->count());

        $this->deliver('refund.failed', $this->refund('re_1', 500, ['status' => 'failed']))->assertOk();
        $this->assertSame(0, BillingSale::query()->count());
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

    public function test_a_deleted_account_keeps_its_rows_and_a_later_refund_breaks_nothing(): void
    {
        $this->deliver('invoice.payment_succeeded', $this->invoice());
        $this->payer->delete();

        $this->deliver('refund.created', $this->refund('re_1', 500))->assertOk();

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
            'customer' => self::CUSTOMER,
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
