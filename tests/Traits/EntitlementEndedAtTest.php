<?php

namespace AnilcanCakir\MagicStarter\Tests\Traits;

use AnilcanCakir\MagicStarter\Contracts\AdministersBilling;
use AnilcanCakir\MagicStarter\Contracts\StartsLocalTrials;
use AnilcanCakir\MagicStarter\Contracts\WritesEntitlement;
use AnilcanCakir\MagicStarter\Enums\BillingProvider;
use AnilcanCakir\MagicStarter\Enums\BillingSource;
use AnilcanCakir\MagicStarter\Enums\PlanStatus;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Models\BillingEvent;
use AnilcanCakir\MagicStarter\Support\EntitlementWrite;
use AnilcanCakir\MagicStarter\Support\PlanTimeSettlement;
use AnilcanCakir\MagicStarter\Support\SystemActor;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteTeam;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteUser;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use AnilcanCakir\MagicStarter\Traits\HasEntitlement;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * When a billable lost its plan: the real end where the package knows it, else the time of the
 * history row that reported the loss. Every write goes through the real write rules.
 */
class EntitlementEndedAtTest extends TestCase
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

        MagicStarter::useUserModel(EndedAtUser::class);

        $this->travelTo($this->at('2026-03-01'));

        foreach ([
            'create_users_table.php',
            'add_guest_and_phone_fields_to_users_table.php',
            'create_teams_table.php',
            'add_cashier_customer_columns_to_billable_table.php',
            'add_entitlement_provenance_to_billable_table.php',
            'create_billing_events_table.php',
            'create_billing_grants_table.php',
            'create_billing_plan_time_table.php',
        ] as $migration) {
            (require __DIR__ . '/../../database/migrations/' . $migration)->up();
        }
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();

        parent::tearDown();
    }

    public function test_a_billable_that_never_had_a_plan_has_no_end(): void
    {
        $this->assertNull($this->endedAt($this->billable()));
    }

    public function test_a_held_plan_has_no_end(): void
    {
        $billable = $this->billable();
        $this->store($billable, 'pro', PlanStatus::ACTIVE, $this->at('2026-04-01'));

        $this->assertNull($this->endedAt($billable));
    }

    public function test_a_period_that_ran_out_ended_at_its_end_not_when_it_was_reported(): void
    {
        $billable = $this->billable();
        $this->store($billable, 'pro', PlanStatus::ACTIVE, $this->at('2026-03-12'));

        $this->travelTo($this->at('2026-03-15'));
        $this->store($billable, null, PlanStatus::EXPIRED);

        $this->assertEndedAt('2026-03-12', $billable);
    }

    public function test_a_plan_taken_away_before_its_period_was_over_ended_when_it_was_reported(): void
    {
        $billable = $this->billable();
        $this->store($billable, 'pro', PlanStatus::ACTIVE, $this->at('2026-04-01'));

        $this->travelTo($this->at('2026-03-10'));
        $this->store($billable, null, PlanStatus::CANCELED);

        $this->assertEndedAt('2026-03-10', $billable);
    }

    /**
     * The dunning window keeps the plan past the period, so the period end is not the end.
     */
    public function test_a_plan_lost_after_dunning_ended_when_it_was_reported(): void
    {
        $billable = $this->billable();
        $this->store($billable, 'pro', PlanStatus::GRACE, $this->at('2026-03-05'));

        $this->travelTo($this->at('2026-03-20'));
        $this->store($billable, null, PlanStatus::EXPIRED);

        $this->assertEndedAt('2026-03-20', $billable);
    }

    public function test_a_status_that_no_longer_grants_is_an_end_although_the_tier_is_kept(): void
    {
        $billable = $this->billable();
        $this->store($billable, 'pro', PlanStatus::ACTIVE, $this->at('2026-04-01'));

        $this->travelTo($this->at('2026-03-08'));
        $this->store($billable, 'pro', PlanStatus::PAUSED, $this->at('2026-04-01'));

        $this->assertEndedAt('2026-03-08', $billable);
    }

    public function test_a_later_change_without_a_plan_on_either_side_does_not_move_the_date(): void
    {
        $billable = $this->billable();
        $this->store($billable, 'pro', PlanStatus::ACTIVE, $this->at('2026-04-01'));

        $this->travelTo($this->at('2026-03-10'));
        $this->store($billable, null, PlanStatus::CANCELED);

        $this->travelTo($this->at('2026-03-18'));
        $this->store($billable, null, PlanStatus::EXPIRED);
        $this->travelTo($this->at('2026-03-19'));
        $this->store($billable, 'free', PlanStatus::ACTIVE);

        $this->assertSame(4, BillingEvent::query()->count());
        $this->assertEndedAt('2026-03-10', $billable);
    }

    /**
     * A plan that came back and then left without a row has no end on record; the older one is not it.
     */
    public function test_an_end_older_than_the_last_plan_on_record_is_not_answered(): void
    {
        $billable = $this->billable();
        $this->store($billable, 'pro', PlanStatus::ACTIVE, $this->at('2026-04-01'));
        $this->travelTo($this->at('2026-03-05'));
        $this->store($billable, null, PlanStatus::CANCELED);
        $this->travelTo($this->at('2026-03-06'));
        $this->store($billable, 'pro', PlanStatus::ACTIVE, $this->at('2026-04-06'));

        $billable->newQuery()->whereKey($billable->getKey())->toBase()->update(['plan' => null]);

        $this->assertNull($this->endedAt($billable));
    }

    public function test_a_grant_that_staff_revoked_ended_when_they_revoked_it(): void
    {
        $billable = $this->billable();
        $administer = $this->app->make(AdministersBilling::class);
        $administer->grant(new SystemActor, $billable, 'pro', 'Comped', $this->at('2026-06-01'));

        $this->travelTo($this->at('2026-03-09'));
        $administer->revoke(new SystemActor, $billable->fresh(), 'Ended early');

        $this->assertEndedAt('2026-03-09', $billable);
    }

    public function test_a_grant_revoked_after_its_expiry_but_before_the_sweep_ended_at_the_revoke(): void
    {
        $billable = $this->billable();
        $administer = $this->app->make(AdministersBilling::class);
        $administer->grant(new SystemActor, $billable, 'pro', 'Comped', $this->at('2026-03-07'));

        // Access lasted until now: a grant stops entitling when something ends it.
        $this->travelTo($this->at('2026-03-09'));
        $administer->revoke(new SystemActor, $billable->fresh(), 'Ended early');

        $this->assertEndedAt('2026-03-09', $billable);
    }

    public function test_the_end_a_claim_names_is_never_later_than_the_report(): void
    {
        $billable = $this->billable();
        $this->store($billable, 'pro', PlanStatus::ACTIVE, $this->at('2026-04-01'));

        $this->travelTo($this->at('2026-03-10'));
        $this->store($billable, null, PlanStatus::CANCELED, endedAt: $this->at('2026-03-30'));

        $this->assertEndedAt('2026-03-10', $billable);
    }

    public function test_a_grant_that_ran_out_ended_at_its_expiry_not_at_the_sweep(): void
    {
        $billable = $this->billable();
        $this->app->make(AdministersBilling::class)
            ->grant(new SystemActor, $billable, 'pro', 'Comped', $this->at('2026-03-07'));

        $this->travelTo($this->at('2026-03-09'));
        $this->artisan('magic-starter:billing:expire-grants')->assertSuccessful();

        $this->assertEndedAt('2026-03-07', $billable);
    }

    public function test_a_local_trial_that_ran_out_ended_then_with_and_without_a_row_for_it(): void
    {
        $billable = $this->billable();
        $this->app->make(StartsLocalTrials::class)->start($billable);

        // 1. Nothing has run: no row says the trial is over.
        $this->travelTo($this->at('2026-03-20'));
        $rows = BillingEvent::query()->count();
        $this->assertEndedAt('2026-03-15', $billable);
        $this->assertSame($rows, BillingEvent::query()->count());

        // 2. The sweep reports it later, and the date stays.
        $this->app->make(PlanTimeSettlement::class)->settle($billable);

        $this->assertNull($billable->fresh()->plan);
        $this->assertEndedAt('2026-03-15', $billable);
    }

    public function test_an_end_whose_row_was_pruned_is_not_known(): void
    {
        $billable = $this->billable();
        $this->store($billable, 'pro', PlanStatus::ACTIVE, $this->at('2026-03-12'));
        $this->travelTo($this->at('2026-03-15'));
        $this->store($billable, null, PlanStatus::EXPIRED);

        config(['magic-starter.billing.events_retention_days' => 30]);
        $this->travelTo($this->at('2026-05-01'));
        $this->artisan('magic-starter:billing:prune')->assertSuccessful();

        $this->assertNull($this->endedAt($billable));
    }

    public function test_one_billable_costs_one_query(): void
    {
        $billable = $this->billable();
        $this->store($billable, 'pro', PlanStatus::ACTIVE, $this->at('2026-04-01'));
        $this->travelTo($this->at('2026-03-10'));
        $this->store($billable, null, PlanStatus::CANCELED);
        $fresh = $billable->fresh();

        DB::enableQueryLog();
        $fresh->entitlementEndedAt();

        $this->assertCount(1, DB::getQueryLog());
    }

    public function test_the_end_of_another_billable_is_not_answered(): void
    {
        $first = $this->billable();
        $second = $this->billable();
        $this->store($first, 'pro', PlanStatus::ACTIVE, $this->at('2026-04-01'));
        $this->travelTo($this->at('2026-03-10'));
        $this->store($first, null, PlanStatus::CANCELED);

        $this->assertNull($this->endedAt($second));
    }

    public function test_a_guest_and_a_team_work_as_billables(): void
    {
        $guest = EndedAtUser::query()->create(['name' => 'Guest', 'is_guest' => true]);

        // The billing columns go on the table of the configured billable.
        config(['magic-starter.billing.billable' => 'team']);
        MagicStarter::useTeamModel(EndedAtTeam::class);

        foreach ([
            'add_cashier_customer_columns_to_billable_table.php',
            'add_entitlement_provenance_to_billable_table.php',
        ] as $migration) {
            (require __DIR__ . '/../../database/migrations/' . $migration)->up();
        }

        $team = EndedAtTeam::query()->create(['user_id' => $guest->getKey(), 'name' => 'Team']);

        foreach ([$guest, $team] as $billable) {
            $this->travelTo($this->at('2026-03-01'));
            $this->store($billable, 'pro', PlanStatus::ACTIVE, $this->at('2026-04-01'));
            $this->travelTo($this->at('2026-03-10'));
            $this->store($billable, null, PlanStatus::CANCELED);

            $this->assertEndedAt('2026-03-10', $billable);
        }
    }

    private function billable(): EndedAtUser
    {
        return EndedAtUser::query()->create([
            'name' => 'Payer',
            'email' => 'payer-' . Str::random(10) . '@example.test',
            'password' => 'secret',
        ]);
    }

    private function at(string $day): CarbonImmutable
    {
        return CarbonImmutable::parse($day . ' 12:00:00');
    }

    /**
     * The claim a store webhook writes, delivered now.
     */
    private function store(
        Model $billable,
        ?string $plan,
        PlanStatus $status,
        ?CarbonImmutable $until = null,
        ?CarbonImmutable $endedAt = null,
    ): void {
        $written = $this->app->make(WritesEntitlement::class)->write(new EntitlementWrite(
            billable: $billable->newQuery()->findOrFail($billable->getKey()),
            plan: $plan,
            status: $status,
            provider: BillingProvider::APP_STORE,
            eventAt: CarbonImmutable::now(),
            authoritative: true,
            source: BillingSource::WEBHOOK,
            currentPeriodEnd: $until,
            endedAt: $endedAt,
        ));

        $this->assertTrue($written);
    }

    private function endedAt(Model $billable): ?string
    {
        return $billable->newQuery()->findOrFail($billable->getKey())->entitlementEndedAt()?->toDateTimeString();
    }

    private function assertEndedAt(string $day, Model $billable): void
    {
        $this->assertSame($this->at($day)->toDateTimeString(), $this->endedAt($billable));
    }
}

class EndedAtUser extends ConcreteUser
{
    use HasEntitlement;

    protected $table = 'users';
}

class EndedAtTeam extends ConcreteTeam
{
    use HasEntitlement;

    protected $table = 'teams';
}
