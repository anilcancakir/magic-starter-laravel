<?php

namespace AnilcanCakir\MagicStarter\Tests\Filament;

use AnilcanCakir\MagicStarter\Contracts\ResolvesAiTaskSettings;
use AnilcanCakir\MagicStarter\Enums\AiRunStatus;
use AnilcanCakir\MagicStarter\Events\AdminActionPerformed;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Filament\MagicStarterPlugin;
use AnilcanCakir\MagicStarter\Filament\Resources\AiModels\Pages\CreateAiModelOverride;
use AnilcanCakir\MagicStarter\Filament\Resources\AiPrompts\Pages\CreateAiPromptOverride;
use AnilcanCakir\MagicStarter\Filament\Resources\AiRuns\AiRunResource;
use AnilcanCakir\MagicStarter\Filament\Resources\AiTasks\AiTaskResource;
use AnilcanCakir\MagicStarter\Filament\Resources\AiTasks\Pages\ListAiTasks;
use AnilcanCakir\MagicStarter\Filament\Resources\AiTasks\Pages\ViewAiTask;
use AnilcanCakir\MagicStarter\Filament\Resources\RemoteSwitches\Pages\CreateRemoteSwitch;
use AnilcanCakir\MagicStarter\Models\AiModelOverride;
use AnilcanCakir\MagicStarter\Models\AiPromptOverride;
use AnilcanCakir\MagicStarter\Models\AiRun;
use AnilcanCakir\MagicStarter\Models\AiTaskOverride;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelRegistry;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelSettings;
use AnilcanCakir\MagicStarter\Support\AiPrompts\PromptRegistry;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskLimits;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskRegistry;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskSchedule;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskStart;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitchRegistry;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteAdminUser;
use Filament\Panel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use RuntimeException;

/**
 * The AI tasks resource: the list read from the registry, the page of a task, and its actions.
 */
class AiTaskResourceTest extends FilamentTestCase
{
    private const KEY = 'photo.estimate';

    /** @var list<AiTaskStart> */
    private array $starts = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('magic-starter.features', [
            Features::aiTasks(),
            Features::aiRuns(),
            Features::aiPrompts(),
            Features::aiModels(),
            Features::remoteSwitches(),
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        app(PromptRegistry::class)->define(
            self::KEY,
            'Photo estimate',
            static fn (): string => 'Estimate the photo.',
            static fn (): string => 'Answer in JSON.',
        );
        app(ModelRegistry::class)->define(self::KEY, 'Photo estimate', ['quick'], new ModelSettings('quick', null, 800));
        app(RemoteSwitchRegistry::class)->define('photo', 'Photo', failClosed: false);
        app(AiTaskRegistry::class)->define(
            key: self::KEY,
            label: 'Photo <b>estimate</b>',
            description: static fn (): string => 'Reads a <script>photo</script>.',
            switch: 'photo',
            limits: new AiTaskLimits(maxSteps: 5, maxDayCostUsd: '2'),
            caps: new AiTaskLimits(maxSteps: 10, maxDayCostUsd: '10'),
            schedule: '*/5 * * * *',
            run: function (AiTaskStart $start): void {
                $this->starts[] = $start;
            },
        );
    }

    public function test_the_resource_is_first_in_the_ai_group_and_mounted_only_with_its_feature(): void
    {
        config()->set('magic-starter.features', []);
        $off = Panel::make()->id('ai-tasks-off')->plugin(MagicStarterPlugin::make());

        config()->set('magic-starter.features', [Features::aiTasks()]);
        $on = Panel::make()->id('ai-tasks-on')->plugin(MagicStarterPlugin::make());

        $this->assertNotContains(AiTaskResource::class, $off->getResources());
        $this->assertContains(AiTaskResource::class, $on->getResources());
        $this->assertLessThan(AiRunResource::getNavigationSort(), AiTaskResource::getNavigationSort());
    }

    public function test_the_pages_are_gated_and_an_unknown_key_is_404(): void
    {
        $urls = [
            AiTaskResource::getUrl('index'),
            AiTaskResource::getUrl('view', ['key' => self::KEY]),
        ];

        foreach ($urls as $url) {
            $this->actingAs($this->user('customer@example.com'))->get($url)->assertForbidden();
            $this->actingAs($this->staff())->get($url)->assertOk();
        }

        $this->actingAs($this->staff())
            ->get(AiTaskResource::getUrl('view', ['key' => 'nobody']))
            ->assertNotFound();
    }

    public function test_reading_the_list_and_a_page_shows_escaped_text_and_creates_no_row(): void
    {
        $this->actingAs($this->staff())->get(AiTaskResource::getUrl('index'))
            ->assertOk()
            ->assertSee('Photo &lt;b&gt;estimate&lt;/b&gt;', false)
            ->assertDontSee('Photo <b>estimate</b>', false);

        $this->get(AiTaskResource::getUrl('view', ['key' => self::KEY]))
            ->assertOk()
            ->assertSee('*/5 * * * *')
            ->assertSee('/ai-models/create?key=photo.estimate', false)
            ->assertDontSee('<script>photo</script>', false);

        $this->assertSame(0, AiTaskOverride::query()->count());
    }

    public function test_the_list_shows_the_figures_of_the_runs(): void
    {
        $this->logRun(AiRunStatus::FAILED, '0.25');
        $this->logRun(AiRunStatus::SUCCEEDED, '0.50');

        Livewire::actingAs($this->staff())->test(ListAiTasks::class)
            ->assertSee('Photo')
            ->assertSee('50%')
            ->assertSee('$0.7500')
            ->assertSee('quick');
    }

    public function test_the_share_of_the_input_read_from_the_cache_is_in_the_list_and_on_the_page(): void
    {
        $this->logRun(AiRunStatus::SUCCEEDED, '0')->update(['input_tokens' => 800, 'cache_read_tokens' => 300]);
        $this->logRun(AiRunStatus::SUCCEEDED, '0')->update(['input_tokens' => 9000]);
        $this->actingAs($this->staff());

        $this->assertSame('37.5%', AiTaskResource::rows()[self::KEY]['cache_share']);
        Livewire::test(ListAiTasks::class)->assertSee('Input from cache (7 days)')->assertSee('37.5%');
        Livewire::test(ViewAiTask::class, ['key' => self::KEY])
            ->assertSee('Input from cache (7 days)')
            ->assertSee('37.5%');
    }

    public function test_without_a_run_that_reported_both_figures_no_cache_share_is_shown(): void
    {
        $this->logRun(AiRunStatus::SUCCEEDED, '0')->update(['input_tokens' => 9000]);
        $this->actingAs($this->staff());

        $this->assertNull(AiTaskResource::rows()[self::KEY]['cache_share']);
        Livewire::test(ViewAiTask::class, ['key' => self::KEY])->assertDontSee('Input from cache');
    }

    public function test_a_cache_nothing_was_read_from_is_shown_as_zero(): void
    {
        $this->logRun(AiRunStatus::SUCCEEDED, '0')->update(['input_tokens' => 9000, 'cache_read_tokens' => 0]);

        $this->assertSame('0%', AiTaskResource::rows()[self::KEY]['cache_share']);
    }

    public function test_a_missing_overrides_table_leaves_the_pages_on_the_code_defaults_without_editors(): void
    {
        Schema::drop('ai_task_overrides');
        $this->actingAs($this->staff());

        $this->get(AiTaskResource::getUrl('index'))->assertOk();
        Livewire::test(ViewAiTask::class, ['key' => self::KEY])
            ->assertSee('*/5 * * * *')
            ->assertActionHidden('editLimits')
            ->assertActionHidden('editSchedule')
            ->assertActionHidden('reset');
    }

    public function test_a_badly_defined_task_does_not_break_the_list(): void
    {
        Exceptions::fake();
        app(AiTaskRegistry::class)->define(key: 'broken', label: 'Broken one', description: 'B', prompt: 'nobody');

        Livewire::actingAs($this->staff())->test(ListAiTasks::class)
            ->assertSee('Broken one')
            ->assertSee('prompt [nobody]')
            ->assertSee('Photo');

        Exceptions::assertReported(\InvalidArgumentException::class);
    }

    public function test_a_missing_part_is_named_in_the_language_of_the_panel(): void
    {
        Exceptions::fake();
        app()->setLocale('tr');
        app(AiTaskRegistry::class)->define(key: 'broken', label: 'B', description: 'B', switch: 'nobody');

        Livewire::actingAs($this->staff())->test(ListAiTasks::class)->assertSee('anahtar [nobody]');
    }

    public function test_a_task_that_cannot_be_read_is_listed_as_faulty(): void
    {
        Exceptions::fake();
        $this->app->bind(ResolvesAiTaskSettings::class, static function (): never {
            throw new RuntimeException('No settings.');
        });

        Livewire::actingAs($this->staff())->test(ListAiTasks::class)
            ->assertSee('This task could not be read.');

        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_the_list_names_the_parts_staff_changed(): void
    {
        AiPromptOverride::query()->create(['key' => self::KEY, 'body' => 'Mine.', 'default_hash' => 'x']);
        AiModelOverride::query()->create(['key' => self::KEY, 'model' => 'quick', 'max_tokens' => 800]);
        AiTaskOverride::query()->create([
            'key' => self::KEY,
            'version' => 1,
            'max_steps' => 3,
            'schedule' => AiTaskSchedule::OFF,
        ]);

        $this->assertSame(
            ['Prompt', 'Model', 'Limits', 'Schedule'],
            AiTaskResource::rows()[self::KEY]['changed'],
        );
    }

    public function test_a_row_the_scheduler_wrote_is_no_change_of_staff(): void
    {
        AiTaskOverride::query()->create(['key' => self::KEY, 'version' => 0]);

        $this->assertSame([], AiTaskResource::rows()[self::KEY]['changed']);
    }

    public function test_a_part_that_is_not_migrated_breaks_neither_the_list_nor_the_page(): void
    {
        Schema::drop('ai_prompt_overrides');
        Schema::drop('ai_model_overrides');
        $this->actingAs($this->staff());

        $this->get(AiTaskResource::getUrl('index'))->assertOk()->assertDontSee('This task could not be read.');
        $this->get(AiTaskResource::getUrl('view', ['key' => self::KEY]))->assertOk();
    }

    public function test_a_task_with_no_parts_has_a_page_without_them(): void
    {
        app(AiTaskRegistry::class)->define(key: 'bare', label: 'Bare', description: 'Nothing but a name.');

        $this->actingAs($this->staff())
            ->get(AiTaskResource::getUrl('view', ['key' => 'bare']))
            ->assertOk()
            ->assertSee('Nothing but a name.')
            ->assertDontSee('/create?key=bare', false);

        $this->assertSame('AI task', AiTaskResource::getModelLabel());
        $this->assertFalse(AiTaskResource::canCreate());
        $this->assertSame('Not scheduled', AiTaskResource::describeSchedule(null));
    }

    public function test_the_next_start_is_read_in_the_timezone_the_card_names(): void
    {
        config(['app.schedule_timezone' => 'Europe/Istanbul']);
        Carbon::setTestNow('2026-03-10 00:00:00');
        app(AiTaskRegistry::class)->define(
            key: 'morning',
            label: 'Morning',
            description: 'M',
            schedule: '0 6 * * *',
            run: static fn (): null => null,
        );

        // 06:00 in Istanbul is 03:00 in the panel's own zone.
        Livewire::actingAs($this->staff())->test(ViewAiTask::class, ['key' => 'morning'])
            ->assertSee('Mar 10, 2026 06:00:00')
            ->assertDontSee('Mar 10, 2026 03:00:00');
    }

    public function test_a_daily_schedule_and_off_are_saved_from_the_page(): void
    {
        $page = Livewire::actingAs($this->staff())->test(ViewAiTask::class, ['key' => self::KEY])
            ->callAction('editSchedule', data: ['mode' => 'daily', 'hour' => 6])
            ->assertHasNoActionErrors()
            ->assertSee('Every day at 06:00');

        $page->callAction('editSchedule', data: ['mode' => 'off'])->assertHasNoActionErrors();

        $this->assertSame('off', AiTaskOverride::query()->sole()->schedule);
    }

    public function test_a_task_that_takes_no_schedule_offers_run_now_and_no_schedule(): void
    {
        $this->defineManual();

        Livewire::actingAs($this->staff())->test(ViewAiTask::class, ['key' => 'manual'])
            ->assertActionVisible('runNow')
            ->assertActionEnabled('runNow')
            ->assertActionVisible('editLimits')
            ->assertActionHidden('editSchedule')
            ->assertActionHidden('reset')
            ->assertDontSee('Runs by itself');
        Livewire::test(ViewAiTask::class, ['key' => self::KEY])
            ->assertActionVisible('editSchedule')
            ->assertSee('Runs by itself');
    }

    public function test_a_schedule_stored_for_a_task_that_takes_none_is_not_shown_and_can_be_reset(): void
    {
        $this->defineManual();
        AiTaskOverride::query()->create(['key' => 'manual', 'version' => 1, 'schedule' => '0 6 * * *']);
        $this->actingAs($this->staff());

        $row = AiTaskResource::rows()['manual'];
        $this->assertSame([[], null], [$row['changed'], $row['next_start']]);

        Livewire::test(ViewAiTask::class, ['key' => 'manual'])
            ->assertDontSee('Runs by itself')
            ->assertActionVisible('reset')
            ->callAction('reset')
            ->assertHasNoActionErrors();

        $this->assertNull(AiTaskOverride::query()->sole()->schedule);
    }

    private function defineManual(): void
    {
        app(AiTaskRegistry::class)->define(
            key: 'manual',
            label: 'Manual',
            description: 'M',
            limits: new AiTaskLimits(maxSteps: 5),
            caps: new AiTaskLimits(maxSteps: 10),
            run: static fn (): null => null,
            schedulable: false,
        );
    }

    public function test_run_now_says_when_no_day_limit_is_set(): void
    {
        app(AiTaskRegistry::class)->define(key: 'free', label: 'Free', description: 'F', run: static fn (): null => null);

        $page = Livewire::actingAs($this->staff())->test(ViewAiTask::class, ['key' => 'free'])
            ->mountAction('runNow');

        $this->assertStringContainsString(
            'No day limit is set',
            (string) $page->instance()->getMountedAction()?->getModalDescription(),
        );
    }

    public function test_run_now_names_the_limit_and_the_starter(): void
    {
        Event::fake([AdminActionPerformed::class]);
        $this->logRun(AiRunStatus::RUNNING, '0.5');
        $staff = $this->staff();

        $page = Livewire::actingAs($staff)->test(ViewAiTask::class, ['key' => self::KEY])
            ->mountAction('runNow');

        $this->assertSame(
            'Day limit: $2.00. Spent today: $0.50. Left: $1.50. A run is open right now.',
            $page->instance()->getMountedAction()?->getModalDescription(),
        );
        $page->callMountedAction()->assertNotified();

        $this->assertCount(1, $this->starts);
        $this->assertSame($staff->getKey(), $this->starts[0]->startedBy);
        Event::assertDispatched(
            AdminActionPerformed::class,
            static fn (AdminActionPerformed $event): bool => $event->action === 'ai_task.started'
                && $event->context === ['key' => self::KEY],
        );
    }

    public function test_run_now_is_disabled_while_the_task_is_switched_off(): void
    {
        \AnilcanCakir\MagicStarter\Models\RemoteSwitch::query()->create(['key' => 'photo', 'state' => 'off']);

        Livewire::actingAs($this->staff())->test(ViewAiTask::class, ['key' => self::KEY])
            ->assertActionDisabled('runNow');

        $this->assertSame([], $this->starts);
    }

    public function test_limits_and_schedule_are_edited_and_reset_on_the_page(): void
    {
        Event::fake([AdminActionPerformed::class]);
        $page = Livewire::actingAs($this->staff())->test(ViewAiTask::class, ['key' => self::KEY])
            ->assertActionHidden('reset')
            ->callAction('editLimits', data: ['max_steps' => 8, 'max_day_cost_usd' => '3.5'])
            ->assertHasNoActionErrors()
            ->callAction('editSchedule', data: ['mode' => 'hours', 'every' => 6])
            ->assertHasNoActionErrors()
            // The cards are rebuilt after the write, in the same request.
            ->assertSee('Every 6 hours');

        $row = AiTaskOverride::query()->sole();
        $this->assertSame([8, '3.50000000', '0 */6 * * *', 2], [
            $row->max_steps,
            $row->max_day_cost_usd,
            $row->schedule,
            $row->version,
        ]);
        Event::assertDispatched(
            AdminActionPerformed::class,
            static fn (AdminActionPerformed $event): bool => $event->action === 'ai_task.saved'
                && $event->context['key'] === self::KEY
                && $event->context['new']['schedule'] === '0 */6 * * *',
        );

        $page->mountAction('editLimits')
            ->assertActionDataSet(['max_day_cost_usd' => '3.50'])
            ->unmountAction()
            ->callAction('reset')
            ->assertHasNoActionErrors();

        $this->assertNull(AiTaskOverride::query()->sole()->schedule);
        Event::assertDispatched(
            AdminActionPerformed::class,
            static fn (AdminActionPerformed $event): bool => $event->action === 'ai_task.reset',
        );
    }

    public function test_the_hours_of_a_schedule_are_named_in_every_shipped_language(): void
    {
        foreach (['en' => ['Every hour', 'Every 6 hours'], 'tr' => ['Her saat', '6 saatte bir']] as $locale => $text) {
            app()->setLocale($locale);

            $this->assertSame($text, [
                AiTaskResource::describeSchedule('0 * * * *'),
                AiTaskResource::describeSchedule('0 */6 * * *'),
            ]);
        }
    }

    public function test_a_limit_above_its_cap_is_refused_on_the_form(): void
    {
        Livewire::actingAs($this->staff())->test(ViewAiTask::class, ['key' => self::KEY])
            ->callAction('editLimits', data: ['max_day_cost_usd' => '11'])
            ->assertNotified();

        $this->assertSame(0, AiTaskOverride::query()->count());
    }

    public function test_the_create_pages_open_on_the_key_in_the_query(): void
    {
        $this->actingAs($this->staff());

        Livewire::withQueryParams(['key' => self::KEY])->test(CreateAiPromptOverride::class)
            ->assertFormSet(['key' => self::KEY, 'body' => 'Estimate the photo.']);
        Livewire::withQueryParams(['key' => self::KEY])->test(CreateAiModelOverride::class)
            ->assertFormSet(['key' => self::KEY, 'model' => 'quick', 'max_tokens' => 800]);
        Livewire::withQueryParams(['key' => 'photo'])->test(CreateRemoteSwitch::class)
            ->assertFormSet(['key' => 'photo']);
        Livewire::withQueryParams(['key' => 'nobody'])->test(CreateAiModelOverride::class)
            ->assertFormSet(['key' => null]);
        Livewire::withQueryParams(['key' => 'nobody'])->test(CreateAiPromptOverride::class)
            ->assertFormSet(['key' => null, 'body' => null]);
    }

    private function logRun(AiRunStatus $status, string $cost): AiRun
    {
        return AiRun::query()->create([
            'feature' => self::KEY,
            'status' => $status,
            'source' => 'code',
            'cost_usd' => $cost,
            'started_at' => now(),
        ]);
    }

    private function staff(): ConcreteAdminUser
    {
        config(['magic-starter.admin.emails' => ['staff@example.com']]);

        return $this->user('staff@example.com');
    }

    private function user(string $email): ConcreteAdminUser
    {
        return ConcreteAdminUser::query()->firstOrCreate(
            ['email' => $email],
            ['name' => 'User', 'password' => 'secret-password', 'email_verified_at' => now()],
        );
    }
}
