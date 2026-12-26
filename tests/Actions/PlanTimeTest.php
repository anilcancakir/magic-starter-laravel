<?php

namespace AnilcanCakir\MagicStarter\Tests\Actions;

use AnilcanCakir\MagicStarter\Console\ExpireBillingGrantsCommand;
use AnilcanCakir\MagicStarter\Console\ReconcileBillingEntitlements;
use AnilcanCakir\MagicStarter\Contracts\AdministersBilling;
use AnilcanCakir\MagicStarter\Contracts\EarnsPlanTime;
use AnilcanCakir\MagicStarter\Contracts\StartsLocalTrials;
use AnilcanCakir\MagicStarter\Contracts\WritesEntitlement;
use AnilcanCakir\MagicStarter\Enums\BillingEventType;
use AnilcanCakir\MagicStarter\Enums\BillingProvider;
use AnilcanCakir\MagicStarter\Enums\BillingSource;
use AnilcanCakir\MagicStarter\Enums\LocalTrialOutcome;
use AnilcanCakir\MagicStarter\Enums\PlanStatus;
use AnilcanCakir\MagicStarter\Events\Billing\EntitlementApplied;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Http\Resources\SubscriptionResource;
use AnilcanCakir\MagicStarter\Listeners\SettlePlanTime;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Models\BillingEvent;
use AnilcanCakir\MagicStarter\Models\BillingPlanTime;
use AnilcanCakir\MagicStarter\Models\Subscription;
use AnilcanCakir\MagicStarter\Support\BillingAdministrationRefused;
use AnilcanCakir\MagicStarter\Support\EntitlementWrite;
use AnilcanCakir\MagicStarter\Support\PlanTimeSettlement;
use AnilcanCakir\MagicStarter\Support\SystemActor;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteUser;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use AnilcanCakir\MagicStarter\Traits\HasEntitlement;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Cashier\Billable;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Subscription as CashierSubscription;
use LogicException;
use RuntimeException;

/**
 * The life of free plan time: a local trial and earned months beside the paid
 * rails, on the real write rules. Rails are played by the claims their
 * webhooks write, delivered in whatever order a test needs.
 */
class PlanTimeTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set([
            'magic-starter.features' => [
                Features::billing(),
                Features::planTime(),
            ],
            'magic-starter.use_uuids' => false,
            'magic-starter.billing.billable' => 'user',
            'magic-starter.billing.tier_order' => ['free', 'pro', 'business'],
            'magic-starter.billing.local_trial' => [
                'plan' => 'business',
                'days' => 14,
            ],
            'magic-starter.billing.revenuecat.secret_api_key' => null,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::useUserModel(PlanTimeUser::class);
        Cashier::useSubscriptionModel(Subscription::class);

        $this->travelTo($this->start());

        $this->migrate([
            'create_users_table.php',
            'add_cashier_customer_columns_to_billable_table.php',
            'add_entitlement_provenance_to_billable_table.php',
            'create_subscriptions_table.php',
            'create_subscription_items_table.php',
            'create_billing_events_table.php',
            'create_billing_grants_table.php',
            'create_billing_plan_time_table.php',
        ]);
    }

    protected function tearDown(): void
    {
        Cashier::useSubscriptionModel(CashierSubscription::class);
        MagicStarter::reset();

        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // The life of a person
    // -------------------------------------------------------------------------

    public function test_trial_end_purchase_earned_month_subscription_end_and_the_month_runs_out(): void
    {
        $billable = $this->makeBillable();

        // 1. The local trial.
        $this->assertSame(LocalTrialOutcome::STARTED, $this->trials()->start($billable));
        $this->assertHolds($billable, 'business', PlanStatus::TRIALING, BillingProvider::MANUAL);
        $this->assertSame(
            $this->start()->addDays(14)->toIso8601String(),
            $this->wire($billable)['trial_ends_at'],
        );

        // 2. It ends without any job having run.
        $this->travelTo($this->start()->addDays(14));
        $this->assertFalse($billable->fresh()->entitled());
        $this->assertSame('expired', $this->wire($billable)['plan_status']);
        $this->assertFalse($this->wire($billable)['subscribed']);
        $this->assertTrue($this->trials()->used($billable));

        // 3. A purchase, of a lower tier than the trial was.
        $this->travelTo($this->start()->addDays(20));
        $this->rail($billable, 'pro', PlanStatus::ACTIVE);
        $this->assertHolds($billable, 'pro', PlanStatus::ACTIVE, BillingProvider::APP_STORE);

        // 4. A month earned while paying waits.
        $this->assertTrue($this->earner()->earn($billable, 'business', 1, 'Referral', 'referral:1'));
        $this->assertBalance($billable, waiting: 1, running: 0, ran: 0);
        $this->assertSame(['waiting' => 1, 'ran' => 0], $this->wire($billable)['earned_months']);

        // 5. A cancellation that still runs changes nothing.
        $this->travelTo($this->start()->addDays(25));
        $this->rail($billable, 'pro', PlanStatus::ACTIVE, renews: false);
        $this->assertBalance($billable, waiting: 1, running: 0, ran: 0);

        // 6. The subscription really ends: the month begins by itself.
        $this->travelTo($this->start()->addDays(50));
        $this->rail($billable, null, PlanStatus::EXPIRED);
        $this->assertHolds($billable, 'business', PlanStatus::ACTIVE, BillingProvider::MANUAL);
        $this->assertBalance($billable, waiting: 0, running: 1, ran: 0);

        // 7. It runs out, without a job.
        $this->travelTo($this->start()->addDays(50)->addMonthNoOverflow());
        $this->assertFalse($billable->fresh()->entitled());
        $this->assertBalance($billable, waiting: 0, running: 0, ran: 1);

        $this->artisan(ExpireBillingGrantsCommand::NAME)->assertSuccessful();
        $this->assertNull($billable->fresh()->plan);
        $this->assertSame('expired', $billable->fresh()->plan_status);
    }

    // -------------------------------------------------------------------------
    // The local trial
    // -------------------------------------------------------------------------

    public function test_a_second_trial_changes_nothing(): void
    {
        $billable = $this->makeBillable();
        $this->trials()->start($billable);
        $this->travelTo($this->start()->addDays(30));
        $before = $billable->fresh()->getAttributes();

        $this->assertSame(LocalTrialOutcome::ALREADY_USED, $this->trials()->start($billable));
        $this->assertSame($before, $billable->fresh()->getAttributes());
        $this->assertSame(1, BillingPlanTime::query()->count());
    }

    public function test_no_trial_starts_and_none_is_used_up_while_a_rail_a_grant_or_earned_time_runs(): void
    {
        $paying = $this->makeBillable();
        $this->rail($paying, 'pro', PlanStatus::ACTIVE);

        $subscribed = $this->makeBillable();
        $this->makeSubscription($subscribed);

        $granted = $this->makeBillable();
        $this->app->make(AdministersBilling::class)->grant($this->operator(), $granted, 'pro', 'Comp', null);

        $earning = $this->makeBillable();
        $this->earner()->earn($earning, 'pro', 1, 'Referral', 'referral:2');

        foreach ([$paying, $subscribed, $granted, $earning] as $billable) {
            $this->assertSame(LocalTrialOutcome::PLAN_ACTIVE, $this->trials()->start($billable));
            $this->assertFalse($this->trials()->used($billable));
        }
    }

    public function test_a_purchase_landing_before_the_lock_starts_no_trial(): void
    {
        $billable = $this->makeBillable();

        Event::listen(TransactionBeginning::class, function () use ($billable): void {
            if (Subscription::query()->count() === 0) {
                $this->makeSubscription($billable);
            }
        });

        $this->assertSame(LocalTrialOutcome::PLAN_ACTIVE, $this->trials()->start($billable));
        $this->assertFalse($this->trials()->used($billable));
    }

    // -------------------------------------------------------------------------
    // Earned months
    // -------------------------------------------------------------------------

    public function test_one_key_counts_once_also_when_another_worker_wrote_it_first(): void
    {
        $billable = $this->makeBillable();

        $this->assertTrue($this->earner()->earn($billable, 'pro', 2, 'Referral', 'order:7'));
        $this->assertFalse($this->earner()->earn($billable, 'pro', 2, 'Referral', 'order:7'));
        $this->assertSame(2, BillingPlanTime::query()->count());

        // The other worker commits between this call and its lock.
        $raced = $this->makeBillable();
        $lands = true;
        Event::listen(TransactionBeginning::class, function () use ($raced, &$lands): void {
            if ($lands) {
                $lands = false;
                $this->earner()->earn($raced, 'pro', 1, 'Referral', 'order:8');
            }
        });

        $this->assertFalse($this->earner()->earn($raced, 'pro', 1, 'Referral', 'order:8'));
        $this->assertSame(1, BillingPlanTime::forBillable($raced)->count());
    }

    public function test_months_of_one_plan_run_end_to_end_without_a_job(): void
    {
        $billable = $this->makeBillable();
        $this->earner()->earn($billable, 'pro', 2, 'Referral', 'a');
        $this->earner()->earn($billable, 'pro', 1, 'Referral', 'b');

        $this->travelTo($this->start()->addMonthsNoOverflow(2)->addDay());

        $this->assertTrue($billable->fresh()->entitled());
        $this->assertBalance($billable, waiting: 0, running: 1, ran: 2);
    }

    public function test_a_month_of_another_plan_begins_when_the_job_finds_the_first_over(): void
    {
        $billable = $this->makeBillable();
        $this->earner()->earn($billable, 'pro', 1, 'Referral', 'a');
        $this->earner()->earn($billable, 'business', 1, 'Referral', 'b');
        $this->assertBalance($billable, waiting: 1, running: 1, ran: 0);

        $this->travelTo($this->start()->addMonthNoOverflow()->addHour());
        $this->artisan(ExpireBillingGrantsCommand::NAME)->assertSuccessful();

        $this->assertHolds($billable, 'business', PlanStatus::ACTIVE, BillingProvider::MANUAL);
        $this->assertBalance($billable, waiting: 0, running: 1, ran: 1);
    }

    public function test_a_subscription_started_during_earned_time_keeps_the_rest(): void
    {
        $billable = $this->makeBillable();
        $this->earner()->earn($billable, 'business', 1, 'Referral', 'a');

        $this->travelTo($this->start()->addDays(10));
        $this->rail($billable, 'pro', PlanStatus::ACTIVE);
        $this->assertBalance($billable, waiting: 1, running: 0, ran: 0);

        // Long after the month would have run out, the rest is still there.
        $this->travelTo($this->start()->addDays(200));
        $this->rail($billable, null, PlanStatus::EXPIRED);

        $this->assertHolds($billable, 'business', PlanStatus::ACTIVE, BillingProvider::MANUAL);
        $rest = $this->start()->diffInSeconds($this->start()->addMonthNoOverflow()) - 10 * 86400;
        $this->assertSame(
            $this->start()->addDays(200)->addSeconds((int) $rest)->getTimestamp(),
            $billable->fresh()->plan_current_period_end === null
                ? null
                : CarbonImmutable::parse($billable->fresh()->plan_current_period_end)->getTimestamp(),
        );
    }

    public function test_a_late_payment_grace_keeps_earned_time_waiting(): void
    {
        $billable = $this->makeBillable();
        $this->rail($billable, 'pro', PlanStatus::ACTIVE);
        $this->earner()->earn($billable, 'pro', 1, 'Referral', 'a');

        $this->travelTo($this->start()->addDay());
        $this->rail($billable, 'pro', PlanStatus::PAST_DUE);

        $this->assertBalance($billable, waiting: 1, running: 0, ran: 0);
    }

    public function test_earned_time_waits_behind_a_card_subscription_only_cashier_knows_of(): void
    {
        $billable = $this->makeBillable();
        $this->makeSubscription($billable);

        $this->earner()->earn($billable, 'pro', 1, 'Referral', 'a');

        $this->assertBalance($billable, waiting: 1, running: 0, ran: 0);
    }

    public function test_earned_time_begins_after_the_trial_and_after_a_grant(): void
    {
        $trialing = $this->makeBillable();
        $this->trials()->start($trialing);
        $this->earner()->earn($trialing, 'pro', 1, 'Referral', 'a');
        $this->assertHolds($trialing, 'business', PlanStatus::TRIALING, BillingProvider::MANUAL);

        $granted = $this->makeBillable();
        $this->app->make(AdministersBilling::class)
            ->grant($this->operator(), $granted, 'business', 'Comp', $this->start()->addDays(5));
        $this->earner()->earn($granted, 'pro', 1, 'Referral', 'a');
        $this->assertBalance($granted, waiting: 1, running: 0, ran: 0);

        $this->travelTo($this->start()->addDays(14));
        $this->artisan(ExpireBillingGrantsCommand::NAME)->assertSuccessful();

        foreach ([$trialing, $granted] as $billable) {
            $this->assertHolds($billable, 'pro', PlanStatus::ACTIVE, BillingProvider::MANUAL);
            $this->assertBalance($billable, waiting: 0, running: 1, ran: 0);
        }
    }

    public function test_a_grant_over_a_running_month_sends_it_back_to_waiting(): void
    {
        $billable = $this->makeBillable();
        $this->earner()->earn($billable, 'pro', 1, 'Referral', 'a');

        $this->travelTo($this->start()->addDays(3));
        $this->app->make(AdministersBilling::class)->grant($this->operator(), $billable, 'business', 'Comp', null);

        $this->assertBalance($billable, waiting: 1, running: 0, ran: 0);
    }

    // -------------------------------------------------------------------------
    // Out of order deliveries
    // -------------------------------------------------------------------------

    public function test_an_older_claim_delivered_after_the_end_does_not_bring_the_subscription_back(): void
    {
        $billable = $this->makeBillable();
        $this->rail($billable, 'pro', PlanStatus::ACTIVE);
        $this->earner()->earn($billable, 'business', 1, 'Referral', 'a');

        $this->travelTo($this->start()->addDays(30));
        $this->rail($billable, null, PlanStatus::EXPIRED);
        $this->rail($billable, 'pro', PlanStatus::ACTIVE, $this->start()->addDays(29));

        $this->assertHolds($billable, 'business', PlanStatus::ACTIVE, BillingProvider::MANUAL);
        $this->assertBalance($billable, waiting: 0, running: 1, ran: 0);
    }

    public function test_an_end_delivered_before_its_older_purchase_leaves_the_trial(): void
    {
        $billable = $this->makeBillable();
        $this->trials()->start($billable);

        $this->travelTo($this->start()->addDay());
        $this->rail($billable, null, PlanStatus::EXPIRED);
        $this->rail($billable, 'pro', PlanStatus::ACTIVE, $this->start()->addHour());

        $this->assertHolds($billable, 'business', PlanStatus::TRIALING, BillingProvider::MANUAL);
    }

    // -------------------------------------------------------------------------
    // Two things at once
    // -------------------------------------------------------------------------

    /**
     * A webhook that read the billable before earned time took the record
     * would otherwise save only the columns that differ from that old read.
     */
    public function test_a_purchase_writing_over_a_stale_read_takes_the_whole_record(): void
    {
        $billable = $this->makeBillable();
        $this->rail($billable, 'pro', PlanStatus::ACTIVE);
        $this->travelTo($this->start()->addDay());
        $this->rail($billable, null, PlanStatus::EXPIRED);

        $this->travelTo($this->start()->addDays(2));
        $stale = $billable->newQuery()->findOrFail($billable->getKey());
        $this->earner()->earn($billable, 'business', 1, 'Referral', 'a');

        $this->app->make(WritesEntitlement::class)->write(new EntitlementWrite(
            billable: $stale,
            plan: 'pro',
            status: PlanStatus::ACTIVE,
            provider: BillingProvider::APP_STORE,
            eventAt: CarbonImmutable::now(),
            authoritative: true,
            source: BillingSource::WEBHOOK,
        ));

        $this->assertHolds($billable, 'pro', PlanStatus::ACTIVE, BillingProvider::APP_STORE);
        $this->assertBalance($billable, waiting: 1, running: 0, ran: 0);
    }

    public function test_a_purchase_landing_as_the_trial_ends_keeps_the_earned_month_waiting(): void
    {
        $billable = $this->makeBillable();
        $this->trials()->start($billable);
        $this->earner()->earn($billable, 'pro', 1, 'Referral', 'a');

        $this->travelTo($this->start()->addDays(14));
        $lands = true;
        Event::listen(TransactionBeginning::class, function () use ($billable, &$lands): void {
            if ($lands) {
                $lands = false;
                $this->rail($billable, 'pro', PlanStatus::ACTIVE);
            }
        });
        $this->artisan(ExpireBillingGrantsCommand::NAME)->assertSuccessful();

        $this->assertHolds($billable, 'pro', PlanStatus::ACTIVE, BillingProvider::APP_STORE);
        $this->assertBalance($billable, waiting: 1, running: 0, ran: 0);
    }

    public function test_a_purchase_delivered_after_the_month_was_closed_gives_the_overlap_back(): void
    {
        $billable = $this->makeBillable();
        $this->earner()->earn($billable, 'pro', 1, 'Referral', 'a');
        $boughtAt = $this->start()->addDays(20);

        $this->travelTo($this->start()->addMonthNoOverflow()->addHour());
        $this->artisan(ExpireBillingGrantsCommand::NAME)->assertSuccessful();
        $this->rail($billable, 'pro', PlanStatus::ACTIVE, $boughtAt);

        $this->assertBalance($billable, waiting: 1, running: 0, ran: 0);
        $this->assertSame(
            (int) $boughtAt->diffInSeconds($this->start()->addMonthNoOverflow(), true),
            BillingPlanTime::query()->firstOrFail()->remaining_seconds,
        );
    }

    public function test_a_month_added_after_the_first_one_closed_is_a_full_month(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-31 12:00:00'));
        $billable = $this->makeBillable();
        $this->earner()->earn($billable, 'pro', 2, 'Referral', 'a');

        $this->travelTo(CarbonImmutable::parse('2027-03-05 12:00:00'));
        $this->artisan(ExpireBillingGrantsCommand::NAME)->assertSuccessful();
        $this->earner()->earn($billable, 'pro', 1, 'Referral', 'b');

        $this->assertSame(
            '2027-04-30',
            CarbonImmutable::parse($billable->fresh()->plan_current_period_end)->toDateString(),
        );
    }

    public function test_a_month_reopened_before_it_began_stays_a_whole_month(): void
    {
        $billable = $this->makeBillable();
        $this->earner()->earn($billable, 'pro', 1, 'Referral', 'a');

        $this->travelTo($this->start()->addMonthNoOverflow()->addHour());
        $this->artisan(ExpireBillingGrantsCommand::NAME)->assertSuccessful();
        $this->rail($billable, 'pro', PlanStatus::ACTIVE, $this->start()->subDay());

        $this->assertBalance($billable, waiting: 1, running: 0, ran: 0);
        $this->assertNull(BillingPlanTime::query()->firstOrFail()->remaining_seconds);
    }

    public function test_chained_months_do_not_drift_at_the_end_of_a_month(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-31 12:00:00'));
        $billable = $this->makeBillable();

        $this->earner()->earn($billable, 'pro', 3, 'Referral', 'a');

        $this->assertSame(
            '2027-04-30',
            CarbonImmutable::parse($billable->fresh()->plan_current_period_end)->toDateString(),
        );
    }

    public function test_a_replacement_subscription_heard_of_late_takes_the_record_at_the_next_run(): void
    {
        config(['magic-starter.billing.products' => [
            'pro_monthly' => ['type' => 'subscription', 'tier' => 'pro', 'refs' => ['stripe_price' => 'price_pro']],
        ]]);
        $billable = $this->makeBillable();
        $now = CarbonImmutable::now();
        $this->claim($billable, BillingProvider::STRIPE, 'pro', PlanStatus::ACTIVE, $now);
        $this->earner()->earn($billable, 'pro', 1, 'Referral', 'a');
        $this->claim($billable, BillingProvider::STRIPE, null, PlanStatus::CANCELED, $now->addSeconds(60));
        $this->makeSubscription($billable);
        $this->claim($billable, BillingProvider::STRIPE, 'pro', PlanStatus::ACTIVE, $now->addSeconds(30));
        $this->assertHolds($billable, 'pro', PlanStatus::ACTIVE, BillingProvider::MANUAL);

        $this->travelTo($now->addSeconds(120));
        $this->artisan(ExpireBillingGrantsCommand::NAME)->assertSuccessful();

        $this->assertHolds($billable, 'pro', PlanStatus::ACTIVE, BillingProvider::STRIPE);
        $this->assertNull($billable->fresh()->plan_current_period_end);
        $this->assertBalance($billable, waiting: 1, running: 0, ran: 0);
    }

    public function test_an_old_cancelled_card_row_leaves_no_last_word_behind(): void
    {
        $billable = $this->makeBillable();
        $this->earner()->earn($billable, 'pro', 1, 'Referral', 'a');
        $this->makeSubscription($billable);
        Subscription::query()->update(['stripe_status' => 'canceled']);

        $this->app->make(ReconcileBillingEntitlements::class)->reconcileStripeSubject($billable->fresh());
        $this->claim(
            $billable,
            BillingProvider::STRIPE,
            'business',
            PlanStatus::ACTIVE,
            CarbonImmutable::now()->subMinute(),
        );

        $this->assertHolds($billable, 'business', PlanStatus::ACTIVE, BillingProvider::STRIPE);
    }

    // -------------------------------------------------------------------------
    // A plan this package did not put there
    // -------------------------------------------------------------------------

    public function test_a_plan_written_by_the_host_is_neither_overwritten_nor_lost(): void
    {
        $billable = $this->makeBillable();
        $this->app->make(WritesEntitlement::class)->write(new EntitlementWrite(
            billable: $billable->fresh(),
            plan: 'business',
            status: PlanStatus::ACTIVE,
            provider: BillingProvider::MANUAL,
            eventAt: CarbonImmutable::now(),
            authoritative: true,
            source: BillingSource::ADMIN,
        ));

        $this->assertSame(LocalTrialOutcome::PLAN_ACTIVE, $this->trials()->start($billable));
        $this->earner()->earn($billable, 'pro', 1, 'Referral', 'a');

        $this->assertHolds($billable, 'business', PlanStatus::ACTIVE, BillingProvider::MANUAL);
        $this->assertBalance($billable, waiting: 1, running: 0, ran: 0);
    }

    public function test_each_rail_keeps_its_own_last_word(): void
    {
        $billable = $this->makeBillable();
        $this->rail($billable, 'pro', PlanStatus::ACTIVE);
        $this->earner()->earn($billable, 'business', 1, 'Referral', 'a');
        $this->travelTo($this->start()->addDays(30));
        $this->rail($billable, null, PlanStatus::EXPIRED);
        $this->claim($billable, BillingProvider::PLAY_STORE, null, PlanStatus::EXPIRED, CarbonImmutable::now());

        $this->rail($billable, 'pro', PlanStatus::ACTIVE, $this->start()->addDays(29));

        $this->assertHolds($billable, 'business', PlanStatus::ACTIVE, BillingProvider::MANUAL);
    }

    // -------------------------------------------------------------------------
    // Take back
    // -------------------------------------------------------------------------

    public function test_taking_back_the_running_month_starts_the_next_and_cannot_be_repeated(): void
    {
        $operator = $this->operator();
        $billable = $this->makeBillable();
        $this->earner()->earn($billable, 'pro', 2, 'Referral', 'a');
        [$first, $second] = BillingPlanTime::forBillable($billable)->orderBy('id')->get()->all();

        $this->travelTo($this->start()->addDays(2));
        $this->earner()->takeBack($operator, $first, 'Refunded order');

        $this->assertBalance($billable, waiting: 0, running: 1, ran: 0);
        $this->assertSame(
            $this->start()->addDays(2)->addMonthNoOverflow()->getTimestamp(),
            $second->fresh()->ends_at->getTimestamp(),
        );

        $this->earner()->takeBack($operator, $second->fresh(), 'Refunded order');
        $this->assertFalse($billable->fresh()->entitled());

        $this->expectException(BillingAdministrationRefused::class);
        $this->earner()->takeBack($operator, $second->fresh(), 'Again');
    }

    public function test_a_taken_back_trial_stays_used(): void
    {
        $billable = $this->makeBillable();
        $this->trials()->start($billable);

        $this->earner()->takeBack($this->operator(), BillingPlanTime::query()->firstOrFail(), 'Abuse');

        $this->assertFalse($billable->fresh()->entitled());
        $this->assertSame(LocalTrialOutcome::ALREADY_USED, $this->trials()->start($billable));
    }

    // -------------------------------------------------------------------------
    // Around it
    // -------------------------------------------------------------------------

    public function test_the_feature_off_sends_no_new_key_and_settles_nothing(): void
    {
        $billable = $this->makeBillable();
        config()->set('magic-starter.features', [Features::billing()]);

        $this->assertArrayNotHasKey('earned_months', $this->wire($billable));
        $this->artisan(ExpireBillingGrantsCommand::NAME)
            ->doesntExpectOutputToContain('plan time')
            ->assertSuccessful();
    }

    public function test_deleting_the_billable_takes_its_rows_along(): void
    {
        $billable = $this->makeBillable();
        $this->earner()->earn($billable, 'pro', 1, 'Referral', 'a');
        $other = $this->makeBillable();
        $this->earner()->earn($other, 'pro', 1, 'Referral', 'a');

        BillingPlanTime::forget($billable);

        $this->assertSame(1, BillingPlanTime::query()->count());
    }

    public function test_billing_doctor_reports_the_table_and_the_trial_plan(): void
    {
        config()->set('magic-starter.billing.local_trial.plan', 'platinum');

        Artisan::call('billing:doctor', ['--json' => true]);
        $output = Artisan::output();

        $this->assertStringContainsString('schema.billing_plan_time', $output);
        $this->assertStringContainsString('billing.local_trial', $output);
    }

    public function test_a_paused_store_plan_keeps_the_months_waiting_and_starts_no_trial(): void
    {
        $billable = $this->makeBillable();
        $now = CarbonImmutable::now();
        $this->claim($billable, BillingProvider::PLAY_STORE, 'pro', PlanStatus::ACTIVE, $now);
        $this->claim($billable, BillingProvider::PLAY_STORE, null, PlanStatus::PAUSED, $now->addSecond());

        $this->earner()->earn($billable, 'pro', 1, 'Referral', 'a');

        $this->assertBalance($billable, waiting: 1, running: 0, ran: 0);
        $this->assertSame(LocalTrialOutcome::PLAN_ACTIVE, $this->trials()->start($billable));
        $this->assertSame('play_store', $billable->fresh()->plan_provider);

        $this->claim($billable, BillingProvider::PLAY_STORE, null, PlanStatus::EXPIRED, $now->addSeconds(2));

        $this->assertBalance($billable, waiting: 0, running: 1, ran: 0);
    }

    // -------------------------------------------------------------------------
    // What is refused, dropped or raced
    // -------------------------------------------------------------------------

    public function test_input_outside_the_bounds_is_refused(): void
    {
        $billable = $this->makeBillable();

        $this->assertThrows(
            fn () => $this->earner()->earn($billable, 'pro', 0, 'Referral', 'a'),
            InvalidArgumentException::class,
        );
        $this->assertThrows(
            fn () => $this->earner()->earn($billable, 'pro', 1, ' ', 'a'),
            InvalidArgumentException::class,
        );
        $this->assertSame(0, BillingPlanTime::query()->count());
    }

    public function test_nothing_is_started_or_earned_without_the_feature(): void
    {
        $billable = $this->makeBillable();
        config()->set('magic-starter.features', [Features::billing()]);

        $this->assertThrows(fn () => $this->trials()->start($billable), LogicException::class);
        $this->assertThrows(
            fn () => $this->earner()->earn($billable, 'pro', 1, 'Referral', 'a'),
            LogicException::class,
        );
    }

    public function test_a_trial_without_a_length_is_a_loud_configuration_fault(): void
    {
        config()->set('magic-starter.billing.local_trial.days', 0);

        $this->assertThrows(fn () => $this->trials()->start($this->makeBillable()), LogicException::class);
    }

    public function test_any_plan_can_be_earned_without_a_published_ranking(): void
    {
        config()->set('magic-starter.billing.tier_order', []);

        $this->assertTrue($this->earner()->earn($this->makeBillable(), 'solo', 1, 'Referral', 'a'));
    }

    public function test_a_write_the_rules_drop_uses_up_no_trial_and_leaves_the_month_waiting(): void
    {
        $this->app->instance(WritesEntitlement::class, new class implements WritesEntitlement
        {
            public function write(EntitlementWrite $write): bool
            {
                return false;
            }
        });
        $billable = $this->makeBillable();

        $this->assertSame(LocalTrialOutcome::PLAN_ACTIVE, $this->trials()->start($billable));
        $this->assertFalse($this->trials()->used($billable));

        $this->earner()->earn($billable, 'pro', 1, 'Referral', 'a');

        $this->assertBalance($billable, waiting: 1, running: 0, ran: 0);
    }

    public function test_a_row_the_check_could_not_see_counts_once(): void
    {
        BillingPlanTime::creating(static function (BillingPlanTime $row): void {
            $attributes = $row->getAttributes();

            if (! $row->getIncrementing()) {
                $attributes[$row->getKeyName()] = (string) Str::uuid();
            }

            DB::table($row->getTable())->insert($attributes);
        });
        $billable = $this->makeBillable();

        $this->assertSame(LocalTrialOutcome::ALREADY_USED, $this->trials()->start($billable));
        $this->assertFalse($this->earner()->earn($billable, 'pro', 1, 'Referral', 'a'));
    }

    public function test_time_of_a_billable_that_is_gone_cannot_be_taken_back(): void
    {
        $billable = $this->makeBillable();
        $this->earner()->earn($billable, 'pro', 1, 'Referral', 'a');
        $billable->newQuery()->whereKey($billable->getKey())->toBase()->delete();

        $this->assertThrows(
            fn () => $this->earner()->takeBack($this->operator(), BillingPlanTime::query()->firstOrFail(), 'Fraud'),
            InvalidArgumentException::class,
        );
    }

    public function test_the_hourly_command_fails_when_a_billable_cannot_be_settled(): void
    {
        $this->earner()->earn($this->makeBillable(), 'pro', 1, 'Referral', 'a');
        $this->mock(PlanTimeSettlement::class)->shouldReceive('settle')->andThrow(new RuntimeException('Down.'));

        $this->artisan(ExpireBillingGrantsCommand::NAME)->assertFailed();
    }

    public function test_billing_doctor_names_a_missing_table_and_an_unset_trial_plan(): void
    {
        config()->set('magic-starter.billing.local_trial.plan', null);
        Schema::drop('billing_plan_time');

        Artisan::call('billing:doctor', ['--json' => true]);
        $output = Artisan::output();

        $this->assertStringContainsString('table is missing', $output);
        $this->assertStringContainsString('No local trial plan is set', $output);
    }

    public function test_billing_doctor_warns_when_the_table_cannot_be_looked_for(): void
    {
        config([
            'database.connections.unreachable' => [
                'driver' => 'sqlite',
                'database' => '/nonexistent/magic-starter-doctor.sqlite',
                'prefix' => '',
            ],
        ]);
        $default = config('database.default');
        config()->set('database.default', 'unreachable');

        Artisan::call('billing:doctor', ['--json' => true]);
        $output = Artisan::output();
        config()->set('database.default', $default);

        $this->assertStringContainsString('so plan time was not checked', $output);
    }

    public function test_an_event_of_an_unknown_billable_type_settles_nothing(): void
    {
        $record = (new BillingEvent)->forceFill([
            'billable_type' => 'gone',
            'billable_id' => '1',
        ]);

        $this->app->make(SettlePlanTime::class)->handle(new EntitlementApplied($record));

        $this->assertSame(0, BillingPlanTime::query()->count());
    }

    // -------------------------------------------------------------------------
    // Records and refusals
    // -------------------------------------------------------------------------

    public function test_each_step_leaves_a_billing_event(): void
    {
        $billable = $this->makeBillable();
        $this->trials()->start($billable);
        $this->rail($billable, 'pro', PlanStatus::ACTIVE);
        $this->earner()->earn($billable, 'pro', 1, 'Referral', 'a');
        $this->travelTo($this->start()->addDays(40));
        $this->rail($billable, null, PlanStatus::EXPIRED);

        foreach ([
            BillingEventType::LOCAL_TRIAL_STARTED,
            BillingEventType::PLAN_TIME_EARNED,
            BillingEventType::PLAN_TIME_STARTED,
        ] as $type) {
            $this->assertSame(1, BillingEvent::query()->where('type', $type->value)->count(), $type->value);
        }
    }

    public function test_time_the_application_takes_back_is_recorded_as_its_own_act(): void
    {
        $billable = $this->makeBillable();
        $this->earner()->earn($billable, 'pro', 1, 'Referral', 'a');

        $this->earner()->takeBack(new SystemActor, BillingPlanTime::query()->firstOrFail(), 'Refunded order');

        $row = BillingEvent::query()->where('type', BillingEventType::PLAN_TIME_TAKEN_BACK->value)->firstOrFail();
        $this->assertSame(BillingSource::SYSTEM, $row->source);
    }

    public function test_an_unranked_plan_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->earner()->earn($this->makeBillable(), 'platinum', 1, 'Referral', 'a');
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * @param  list<string>  $migrations
     */
    protected function migrate(array $migrations): void
    {
        foreach ($migrations as $migration) {
            (require __DIR__ . '/../../database/migrations/' . $migration)->up();
        }
    }

    protected function start(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-10-10 12:00:00');
    }

    protected function trials(): StartsLocalTrials
    {
        return $this->app->make(StartsLocalTrials::class);
    }

    protected function earner(): EarnsPlanTime
    {
        return $this->app->make(EarnsPlanTime::class);
    }

    protected function operator(): PlanTimeUser
    {
        return PlanTimeUser::query()->create([
            'name' => 'Operator',
            'email' => 'operator-' . Str::random(10) . '@example.test',
            'password' => 'secret',
        ]);
    }

    protected function makeBillable(): Model
    {
        return PlanTimeUser::query()->create([
            'name' => 'Payer',
            'email' => 'payer-' . Str::random(10) . '@example.test',
            'password' => 'secret',
        ]);
    }

    protected function makeSubscription(Model $billable): void
    {
        (new Subscription)->forceFill([
            $billable->getForeignKey() => $billable->getKey(),
            'type' => 'default',
            'stripe_id' => 'sub_' . Str::random(10),
            'stripe_status' => 'active',
            'stripe_price' => 'price_pro',
            'quantity' => 1,
        ])->save();
    }

    /**
     * The claim a store webhook writes, delivered now and stamped [$eventAt].
     */
    protected function rail(
        Model $billable,
        ?string $plan,
        PlanStatus $status,
        ?CarbonImmutable $eventAt = null,
        bool $renews = true,
    ): void {
        $this->claim($billable, BillingProvider::APP_STORE, $plan, $status, $eventAt ?? CarbonImmutable::now(), $renews);
    }

    protected function claim(
        Model $billable,
        BillingProvider $provider,
        ?string $plan,
        PlanStatus $status,
        CarbonImmutable $eventAt,
        bool $renews = true,
    ): void {
        $this->app->make(WritesEntitlement::class)->write(new EntitlementWrite(
            billable: $billable->newQuery()->findOrFail($billable->getKey()),
            plan: $plan,
            status: $status,
            provider: $provider,
            eventAt: $eventAt,
            authoritative: true,
            source: BillingSource::WEBHOOK,
            renews: $renews,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    protected function wire(Model $billable): array
    {
        return SubscriptionResource::make($billable->newQuery()->findOrFail($billable->getKey()))
            ->toArray(Request::create('/'));
    }

    protected function assertHolds(Model $billable, string $plan, PlanStatus $status, BillingProvider $provider): void
    {
        $fresh = $billable->newQuery()->findOrFail($billable->getKey());

        $this->assertSame(
            [$plan, $status->value, $provider->value],
            [$fresh->plan, $fresh->plan_status, $fresh->plan_provider],
        );
        $this->assertTrue($fresh->entitled());
    }

    protected function assertBalance(Model $billable, int $waiting, int $running, int $ran): void
    {
        $balance = $this->earner()->balance($billable);

        $this->assertSame(
            [$waiting, $running, $ran],
            [$balance->waiting, $balance->running, $balance->ran],
            'waiting, running, ran',
        );
    }
}

class PlanTimeUser extends ConcreteUser
{
    use Billable;
    use HasEntitlement;

    protected $table = 'users';

    public function getForeignKey(): string
    {
        return 'user_id';
    }
}
