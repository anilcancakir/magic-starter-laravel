<?php

namespace AnilcanCakir\MagicStarter\Tests\Http;

use AnilcanCakir\MagicStarter\Contracts\SuspendsUsers;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Models\Subscription;
use AnilcanCakir\MagicStarter\Models\SubscriptionItem;
use AnilcanCakir\MagicStarter\Tests\Fixtures\BillableTeam;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteUser;
use AnilcanCakir\MagicStarter\Tests\Support\StripeHttpStub;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Cashier\Billable;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Subscription as CashierSubscription;
use Laravel\Cashier\SubscriptionItem as CashierSubscriptionItem;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\SanctumServiceProvider;

/**
 * A deletion is refused while a subscription bills the account, so a suspended subscriber has to be
 * able to end it, and nothing more.
 */
final class AccountSuspensionBillingTest extends TestCase
{
    private const PASSWORD = 'A-long-Password-1';

    private StripeHttpStub $stripe;

    /**
     * @param  \Illuminate\Foundation\Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            SanctumServiceProvider::class,
            MagicStarterServiceProvider::class,
        ];
    }

    /**
     * @param  \Illuminate\Foundation\Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $app['config']->set('cashier.secret', 'sk_test_suspension');
        $app['config']->set('magic-starter.features', [
            Features::suspensions(),
            Features::teams(),
            Features::billing(),
        ]);
        $app['config']->set('magic-starter.billing.tier_order', ['free', 'pro']);
        $app['config']->set('auth.providers.users.model', SuspendedSubscriber::class);
        $app['config']->set('magic-starter.models.user', SuspendedSubscriber::class);
        $app['config']->set('magic-starter.models.team', BillableTeam::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2030-01-10 12:00:00');
        MagicStarter::useUserModel(SuspendedSubscriber::class);
        MagicStarter::useTeamModel(BillableTeam::class);
        Cashier::useSubscriptionModel(Subscription::class);
        Cashier::useSubscriptionItemModel(SubscriptionItem::class);
        $this->stripe = StripeHttpStub::install();
    }

    protected function tearDown(): void
    {
        StripeHttpStub::uninstall();
        Cashier::useCustomerModel('App\\Models\\User');
        Cashier::useSubscriptionModel(CashierSubscription::class);
        Cashier::useSubscriptionItemModel(CashierSubscriptionItem::class);
        MagicStarter::reset();

        parent::tearDown();
    }

    public function test_a_suspended_subscriber_reads_billing_opens_the_portal_and_cancels(): void
    {
        $this->migrateFor('user');
        $member = $this->member();
        $this->subscribe($member);
        $this->suspend($member);

        $this->as($member)->getJson('/billing')->assertOk()->assertJsonPath('data.plan', 'pro');

        $this->stripe->answer(['id' => 'bps_1', 'object' => 'billing_portal.session', 'url' => 'https://portal.test']);
        $this->as($member)->getJson('/billing/portal?return_url=https://app.test')
            ->assertOk()
            ->assertJsonPath('portal_url', 'https://portal.test');

        $this->cancel($member);
    }

    public function test_a_suspended_subscriber_still_buys_and_changes_nothing(): void
    {
        $this->migrateFor('user');
        $member = $this->member();
        $this->subscribe($member);
        $this->suspend($member);

        foreach ([
            ['POST', '/billing/checkout'],
            ['POST', '/billing/swap'],
            ['GET', '/billing/plans'],
            ['GET', '/billing/invoices'],
            ['GET', '/billing/payment-method'],
        ] as [$method, $uri]) {
            $this->as($member)->json($method, $uri, ['product' => 'pro_monthly'])
                ->assertForbidden()
                ->assertJsonPath('code', 'account_suspended');
        }

        $this->assertSame([], $this->stripe->requests);
    }

    /**
     * Cancelling ends the renewal, and the billing check lets the account go once the paid period is over.
     */
    public function test_a_cancelled_subscriber_deletes_the_account_once_the_paid_period_is_over(): void
    {
        $this->migrateFor('user');
        $member = $this->member();
        $this->subscribe($member);
        $this->suspend($member);

        $this->deleteAccount($member)->assertUnprocessable()->assertJsonPath('code', 'subscription_active');
        $this->cancel($member);
        $this->deleteAccount($member)->assertUnprocessable()->assertJsonPath('code', 'subscription_active');

        Carbon::setTestNow('2030-02-02 12:00:00');

        $this->deleteAccount($member)->assertAccepted();
        $this->assertNotNull($member->refresh()->getAttribute('deletion_scheduled_at'));
    }

    public function test_a_store_subscriber_is_told_that_the_store_manages_it(): void
    {
        $this->migrateFor('user');
        $member = $this->member();
        $member->forceFill([
            'plan' => 'pro',
            'plan_status' => 'active',
            'plan_provider' => 'app_store',
        ])->save();
        $this->suspend($member);

        $this->as($member)->getJson('/billing')->assertOk()->assertJsonPath('data.provider', 'app_store');
        $this->as($member)->postJson('/billing/cancel')
            ->assertConflict()
            ->assertJsonPath('billing.reason', 'managed_by_store');
    }

    /**
     * The billing routes act on the current team, so the owner of a paid team that is not the
     * current one has to switch to it first.
     */
    public function test_the_suspended_owner_of_a_paid_team_switches_to_it_and_cancels(): void
    {
        $this->migrateFor('team');
        $owner = $this->member();
        $current = $this->team($owner, 'Current');
        $paid = $this->team($owner, 'Paid');
        $this->subscribe($paid);
        $owner->forceFill(['current_team_id' => $current->getKey()])->save();
        $this->suspend($owner);

        $this->deleteAccount($owner)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'team_has_active_subscription')
            ->assertJsonPath('team_ids', [(string) $paid->getKey()]);
        $this->as($owner)->postJson('/billing/cancel')->assertNotFound();

        $this->as($owner)->putJson('/user/current-team', ['team_id' => $paid->getKey()])->assertOk();

        $this->as($owner)->getJson('/billing')->assertOk()->assertJsonPath('data.plan', 'pro');
        $this->cancel($owner);
    }

    public function test_a_suspended_member_of_a_paid_team_does_not_cancel_for_its_owner(): void
    {
        $this->migrateFor('team');
        $paid = $this->team($this->member('owner@example.test'), 'Paid');
        $this->subscribe($paid);
        $member = $this->member();
        $paid->users()->attach($member->getKey(), ['role' => 'member']);
        $member->forceFill(['current_team_id' => $paid->getKey()])->save();
        $this->suspend($member);

        $this->as($member)->postJson('/billing/cancel')->assertForbidden()->assertJsonMissingPath('code');
        $this->as($member)->getJson('/billing/portal')->assertForbidden()->assertJsonMissingPath('code');

        $this->assertSame([], $this->stripe->requests);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * The billing migrations put their columns on the configured subject, so it is named before they run.
     *
     * @param  'team'|'user'  $billable
     */
    private function migrateFor(string $billable): void
    {
        config(['magic-starter.billing.billable' => $billable]);
        Cashier::useCustomerModel(MagicStarter::billableModel());

        foreach ([
            'create_users_table.php',
            'create_personal_access_tokens_table.php',
            'add_deletion_columns_to_users_table.php',
            'create_teams_table.php',
            'create_team_user_table.php',
            'add_suspension_columns_to_users_table.php',
            'add_cashier_customer_columns_to_billable_table.php',
            'add_entitlement_provenance_to_billable_table.php',
            'add_plan_charging_provider_to_billable_table.php',
            'create_subscriptions_table.php',
            'create_subscription_items_table.php',
            'create_billing_events_table.php',
        ] as $file) {
            (require __DIR__ . '/../../database/migrations/' . $file)->up();
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_guest')->default(false);
            $table->string('current_team_id')->nullable();
        });
    }

    private function member(string $email = 'member@example.test'): SuspendedSubscriber
    {
        return SuspendedSubscriber::query()->create([
            'name' => 'Member',
            'email' => $email,
            'password' => bcrypt(self::PASSWORD),
        ]);
    }

    private function team(SuspendedSubscriber $owner, string $name): BillableTeam
    {
        return BillableTeam::query()->create([
            'name' => $name,
            'personal_team' => false,
            'user_id' => $owner->getKey(),
        ]);
    }

    private function subscribe(SuspendedSubscriber|BillableTeam $subject): void
    {
        $subject->forceFill([
            'stripe_id' => 'cus_1',
            'plan' => 'pro',
            'plan_status' => 'active',
            'plan_provider' => 'stripe',
        ])->save();
        $subscription = $subject->subscriptions()->create([
            'type' => 'default',
            'stripe_id' => 'sub_1',
            'stripe_status' => 'active',
            'stripe_price' => 'price_pro',
            'quantity' => 1,
        ]);
        $subscription->items()->create([
            'stripe_id' => 'si_1',
            'stripe_product' => 'prod_pro',
            'stripe_price' => 'price_pro',
            'quantity' => 1,
        ]);
    }

    private function suspend(SuspendedSubscriber $member): void
    {
        $this->app->make(SuspendsUsers::class)->suspend(
            $this->member('staff@example.test'),
            $member,
            ['reason' => 'spam'],
        );
    }

    /**
     * Cancel through the API at the end of the paid period, 2030-02-01, which Cashier reads from the item.
     */
    private function cancel(SuspendedSubscriber $member): void
    {
        $this->stripe->answer([
            'id' => 'sub_1',
            'object' => 'subscription',
            'status' => 'active',
            'cancel_at_period_end' => true,
        ]);
        $this->stripe->answer([
            'id' => 'si_1',
            'object' => 'subscription_item',
            'current_period_end' => Carbon::parse('2030-02-01 12:00:00')->getTimestamp(),
        ]);

        $this->as($member)->postJson('/billing/cancel')->assertOk();

        $this->assertCount(1, $this->stripe->requestsTo('post', '/v1/subscriptions/sub_1'));
    }

    private function deleteAccount(SuspendedSubscriber $member): TestResponse
    {
        return $this->as($member)->deleteJson('/user', ['password' => self::PASSWORD]);
    }

    /**
     * The next request as the member, with a token of its own and no caller cached from the last one.
     */
    private function as(SuspendedSubscriber $member): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($member->createToken('phone')->plainTextToken);
    }
}

/**
 * An account Cashier bills.
 */
final class SuspendedSubscriber extends ConcreteUser
{
    use Billable;
    use HasApiTokens;
}
