<?php

namespace AnilcanCakir\MagicStarter\Tests\Filament;

use AnilcanCakir\MagicStarter\Contracts\EarnsPlanTime;
use AnilcanCakir\MagicStarter\Enums\PlanTimeEndReason;
use AnilcanCakir\MagicStarter\Events\AdminActionPerformed;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Filament\Resources\Billing\RelationManagers\PlanTimeRelationManager;
use AnilcanCakir\MagicStarter\Filament\Resources\Teams\Pages\EditTeam;
use AnilcanCakir\MagicStarter\Filament\Resources\Teams\TeamResource;
use AnilcanCakir\MagicStarter\Filament\Resources\Users\UserResource;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Models\BillingPlanTime;
use AnilcanCakir\MagicStarter\Tests\Fixtures\BillableTeam;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteAdminUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * The plan time tab of a billable: its trial and earned months, and the
 * take-back with a reason. The application bills teams here.
 */
class PlanTimeRelationManagerTest extends FilamentTestCase
{
    private const ADMIN_EMAIL = 'ops@example.com';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set([
            'magic-starter.features' => [
                Features::teams(),
                Features::billing(),
                Features::planTime(),
            ],
            'magic-starter.use_uuids' => false,
            'magic-starter.billing.billable' => 'team',
            'magic-starter.billing.tier_order' => ['free', 'pro', 'business'],
            'magic-starter.admin.emails' => [self::ADMIN_EMAIL],
            'magic-starter.admin.billing_emails' => [],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::useTeamModel(BillableTeam::class);
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();

        parent::tearDown();
    }

    public function test_the_tab_sits_on_the_billable_resource_only_with_the_feature(): void
    {
        $this->assertContains(PlanTimeRelationManager::class, TeamResource::getRelations());
        $this->assertNotContains(PlanTimeRelationManager::class, UserResource::getRelations());

        config()->set('magic-starter.features', [Features::teams(), Features::billing()]);

        $this->assertNotContains(PlanTimeRelationManager::class, TeamResource::getRelations());
    }

    public function test_staff_take_a_month_back_with_a_reason_and_it_is_audited(): void
    {
        $team = $this->team();
        $this->app->make(EarnsPlanTime::class)->earn($team, 'pro', 2, 'Referral', 'a');
        [$first, $second] = BillingPlanTime::forBillable($team)->orderBy('id')->get()->all();
        Event::fake([AdminActionPerformed::class]);

        $this->tab($team)
            ->assertCanSeeTableRecords([$first, $second])
            ->callTableAction('takeBack', $first, ['reason' => 'Refunded order'])
            ->assertHasNoTableActionErrors();

        $this->assertSame(PlanTimeEndReason::REVOKED, $first->fresh()->end_reason);
        $this->tab($team)
            ->assertTableActionHidden('takeBack', $first->fresh())
            ->assertTableActionVisible('takeBack', $second->fresh());
        Event::assertDispatched(
            AdminActionPerformed::class,
            static fn (AdminActionPerformed $event): bool => $event->action === 'billing.plan_time_taken_back',
        );
    }

    public function test_a_month_past_its_end_reads_as_run_before_a_job_closes_it(): void
    {
        $team = $this->team();
        $this->app->make(EarnsPlanTime::class)->earn($team, 'pro', 1, 'Referral', 'a');
        $month = BillingPlanTime::query()->firstOrFail();

        $this->travel(32)->days();

        $this->tab($team)->assertTableColumnStateSet('state', 'Ran', $month);
    }

    public function test_an_admin_without_billing_clearance_cannot_take_back(): void
    {
        config()->set('magic-starter.admin.billing_emails', ['somebody-else@example.com']);
        $team = $this->team();
        $this->app->make(EarnsPlanTime::class)->earn($team, 'pro', 1, 'Referral', 'a');

        $this->tab($team)->assertTableActionHidden('takeBack', BillingPlanTime::query()->firstOrFail());
    }

    private function team(): Model
    {
        return BillableTeam::query()->create([
            'name' => 'Team',
            'personal_team' => false,
            'user_id' => $this->admin()->getKey(),
        ]);
    }

    private function tab(Model $team): Testable
    {
        return Livewire::actingAs($this->admin())->test(PlanTimeRelationManager::class, [
            'ownerRecord' => $team->fresh(),
            'pageClass' => EditTeam::class,
        ]);
    }

    private function admin(): ConcreteAdminUser
    {
        return ConcreteAdminUser::query()->where('email', self::ADMIN_EMAIL)->first()
            ?? ConcreteAdminUser::query()->create([
                'name' => 'Ops',
                'email' => self::ADMIN_EMAIL,
                'password' => 'secret',
                'email_verified_at' => now(),
            ]);
    }
}
