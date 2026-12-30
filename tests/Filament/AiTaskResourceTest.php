<?php

namespace AnilcanCakir\MagicStarter\Tests\Filament;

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
use AnilcanCakir\MagicStarter\Models\AiRun;
use AnilcanCakir\MagicStarter\Models\AiTaskOverride;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelRegistry;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelSettings;
use AnilcanCakir\MagicStarter\Support\AiPrompts\PromptRegistry;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskLimits;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskRegistry;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskStart;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitchRegistry;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteAdminUser;
use Filament\Panel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;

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

    public function test_a_missing_overrides_table_leaves_the_pages_on_the_code_defaults_without_editors(): void
    {
        \Illuminate\Support\Facades\Schema::drop('ai_task_overrides');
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
