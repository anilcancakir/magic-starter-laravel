<?php

namespace AnilcanCakir\MagicStarter\Tests\Filament;

use AnilcanCakir\MagicStarter\Contracts\ResetsAiModelSettings;
use AnilcanCakir\MagicStarter\Contracts\SavesAiModelSettings;
use AnilcanCakir\MagicStarter\Enums\AiModelOverrideStatus;
use AnilcanCakir\MagicStarter\Enums\AiModelSettingsRefusal;
use AnilcanCakir\MagicStarter\Events\AdminActionPerformed;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Filament\MagicStarterPlugin;
use AnilcanCakir\MagicStarter\Filament\Resources\AiModels\AiModelOverrideResource;
use AnilcanCakir\MagicStarter\Filament\Resources\AiModels\Pages\CreateAiModelOverride;
use AnilcanCakir\MagicStarter\Filament\Resources\AiModels\Pages\EditAiModelOverride;
use AnilcanCakir\MagicStarter\Filament\Resources\AiModels\Pages\ListAiModelOverrides;
use AnilcanCakir\MagicStarter\Filament\Resources\AiModels\RelationManagers\VersionsRelationManager;
use AnilcanCakir\MagicStarter\Models\AiModelOverride;
use AnilcanCakir\MagicStarter\Models\AiModelSettingsVersion;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelRegistry;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelSettings;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteAdminUser;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Panel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

/**
 * The model workbench: staff choose the settings of a registered task, read
 * when they are not applied, and bring an earlier version back.
 *
 * The ai-models feature is on while the application boots, because the
 * resource's routes are registered at that moment.
 */
class AiModelOverrideResourceTest extends FilamentTestCase
{
    private const KEY = 'photo.estimate';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('magic-starter.features', [Features::aiModels()]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerTask(['junior', 'quick', 'senior']);
    }

    public function test_the_resource_is_mounted_only_with_the_ai_models_feature(): void
    {
        config()->set('magic-starter.features', []);
        $off = Panel::make()->id('ai-models-off')->plugin(MagicStarterPlugin::make());

        config()->set('magic-starter.features', [Features::aiModels()]);
        $on = Panel::make()->id('ai-models-on')->plugin(MagicStarterPlugin::make());
        $dropped = Panel::make()->id('ai-models-dropped')->plugin(
            MagicStarterPlugin::make()->withoutResources(['ai_models']),
        );

        $this->assertNotContains(AiModelOverrideResource::class, $off->getResources());
        $this->assertContains(AiModelOverrideResource::class, $on->getResources());
        $this->assertNotContains(AiModelOverrideResource::class, $dropped->getResources());
    }

    public function test_a_user_who_is_not_staff_cannot_reach_the_workbench(): void
    {
        $override = $this->save();
        $urls = [
            AiModelOverrideResource::getUrl('index'),
            AiModelOverrideResource::getUrl('create'),
            AiModelOverrideResource::getUrl('edit', ['record' => $override]),
        ];

        foreach ($urls as $url) {
            $this->actingAs($this->user('customer@example.com'))->get($url)->assertForbidden();
            // The control: the 403 above comes from the gate, not from a page that does not exist.
            $this->actingAs($this->staff())->get($url)->assertOk();
        }
    }

    public function test_the_list_says_which_settings_are_applied(): void
    {
        app(ModelRegistry::class)->define('chat', 'Chat', ['quick'], new ModelSettings('quick', null, 800));
        app(ModelRegistry::class)->define('digest', 'Digest', ['quick'], new ModelSettings('quick', null, 800));
        $current = $this->save();
        $notApplied = $this->row('chat', 'retired');
        $reset = $this->row('digest', null);
        $orphaned = $this->row('gone.task', 'junior');

        Livewire::actingAs($this->staff())->test(ListAiModelOverrides::class)
            ->assertCanSeeTableRecords([$current, $notApplied, $reset, $orphaned])
            ->assertTableColumnStateSet('status', AiModelOverrideStatus::CURRENT, $current)
            ->assertTableColumnStateSet('status', AiModelOverrideStatus::NOT_APPLIED, $notApplied)
            ->assertTableColumnStateSet('status', AiModelOverrideStatus::DEFAULTS, $reset)
            ->assertTableColumnStateSet('status', AiModelOverrideStatus::ORPHANED, $orphaned)
            ->assertTableColumnStateSet('label', 'Photo estimate', $current);
    }

    public function test_choosing_a_task_fills_its_code_defaults_and_offers_only_its_allowed_models(): void
    {
        Livewire::actingAs($this->staff())->test(CreateAiModelOverride::class)
            ->set('data.key', self::KEY)
            ->assertFormSet([
                'model' => 'junior',
                'fallback' => 'quick',
                'max_tokens' => 1500,
                'temperature' => null,
            ])
            ->assertFormFieldExists('model', checkFieldUsing: static fn (Select $field): bool => $field->getOptions()
                === ['junior' => 'junior', 'quick' => 'quick', 'senior' => 'senior'])
            ->assertFormFieldExists('fallback', checkFieldUsing: static fn (Select $field): bool => $field->getOptions()
                === ['quick' => 'quick', 'senior' => 'senior']);
    }

    public function test_clearing_the_chosen_task_empties_the_fields_it_filled(): void
    {
        Livewire::actingAs($this->staff())->test(CreateAiModelOverride::class)
            ->set('data.key', self::KEY)
            ->assertFormSet(['model' => 'junior', 'loaded_version' => 0])
            ->set('data.key', null)
            ->assertFormSet([
                'model' => null,
                'fallback' => null,
                'max_tokens' => null,
                'temperature' => null,
                'loaded_version' => null,
            ]);
    }

    public function test_the_task_select_leaves_out_a_task_that_has_a_row(): void
    {
        app(ModelRegistry::class)->define('chat', 'Chat', ['quick'], new ModelSettings('quick', null, 800));
        $this->save();

        Livewire::actingAs($this->staff())->test(CreateAiModelOverride::class)
            ->assertFormFieldExists('key', checkFieldUsing: static fn (Select $field): bool => $field->getOptions()
                === ['chat' => 'Chat']);
    }

    public function test_creating_saves_through_the_contract_with_the_signed_in_staff_as_the_author(): void
    {
        Event::fake([AdminActionPerformed::class]);
        $staff = $this->staff();

        Livewire::actingAs($staff)->test(CreateAiModelOverride::class)
            ->set('data.key', self::KEY)
            ->fillForm(['model' => 'senior', 'fallback' => null, 'max_tokens' => 700, 'temperature' => 0.4])
            ->call('create')
            ->assertHasNoFormErrors();

        $version = AiModelSettingsVersion::query()->sole();
        $this->assertSame('senior', $version->model);
        $this->assertNull($version->fallback);
        $this->assertSame(700, $version->max_tokens);
        $this->assertSame(0.4, $version->temperature);
        $this->assertTrue($staff->is($version->changedBy));
        Event::assertDispatched(
            AdminActionPerformed::class,
            static fn (AdminActionPerformed $event): bool => $event->action === 'ai_model.saved'
                && $event->subject instanceof AiModelOverride,
        );
    }

    public function test_a_value_out_of_bounds_shows_on_its_field_and_writes_nothing(): void
    {
        $override = $this->save();

        foreach ([
            ['model' => 'typo'],
            ['fallback' => 'typo'],
            ['fallback' => 'junior'],
            ['max_tokens' => 0],
            ['max_tokens' => 32769],
            ['temperature' => -0.1],
            ['temperature' => 2.1],
            ['temperature' => 0.125],
        ] as $state) {
            $this->edit($override)
                ->fillForm($state)
                ->call('save')
                ->assertHasFormErrors(array_keys($state));
        }

        $this->assertSame(1, AiModelSettingsVersion::query()->count());
    }

    public function test_the_temperature_field_carries_the_tasks_highest_temperature(): void
    {
        $this->registerTask(['junior', 'quick'], maxTemperature: 1.0);
        $override = $this->save(['temperature' => 1]);

        $this->edit($override)
            ->assertSee('From 0 to 1 with at most two decimals.')
            ->fillForm(['temperature' => 1.1])
            ->call('save')
            ->assertHasFormErrors(['temperature' => 'max']);

        $this->assertSame(1.0, $override->refresh()->temperature);
    }

    public function test_a_task_that_takes_no_temperature_shows_no_field_and_stores_none(): void
    {
        $override = $this->save(['temperature' => 0.7]);
        $this->registerTask(['junior', 'quick'], maxTemperature: null);
        app(ModelRegistry::class)->define(
            'plan',
            'Plan',
            ['quick'],
            new ModelSettings('quick', null, 800),
            maxTemperature: null,
        );

        $this->edit($override)
            ->assertFormFieldHidden('temperature')
            ->assertSee('This task takes no temperature.')
            ->fillForm(['max_tokens' => 700])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(700, $override->refresh()->max_tokens);
        $this->assertNull($override->temperature);

        Livewire::actingAs($this->staff())->test(CreateAiModelOverride::class)
            ->assertFormFieldVisible('temperature')
            ->set('data.key', 'plan')
            ->assertFormFieldHidden('temperature')
            ->set('data.temperature', 0.7)
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertNull(AiModelOverride::query()->where('key', 'plan')->sole()->temperature);
    }

    public function test_an_edit_saves_a_new_version_and_reloads_the_page(): void
    {
        $override = $this->save();

        $this->edit($override)
            ->assertFormSet(['model' => 'junior', 'max_tokens' => 900])
            ->fillForm(['model' => 'senior'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertRedirect(AiModelOverrideResource::getUrl('edit', ['record' => $override]));

        $this->assertSame('senior', $override->refresh()->model);
        $this->assertSame(2, AiModelSettingsVersion::query()->count());
    }

    public function test_a_stale_edit_form_does_not_undo_a_newer_save(): void
    {
        $override = $this->save();
        $ayse = $this->edit($override);
        $mehmet = $this->edit($override);

        $ayse->fillForm(['model' => 'quick', 'fallback' => null])->call('save')->assertHasNoFormErrors();
        $mehmet->fillForm(['temperature' => 0.4])->call('save')->assertNoRedirect();

        $this->assertStaleFormNotified();
        $this->assertSame('quick', $override->refresh()->model);
        $this->assertNull($override->temperature);
        $this->assertSame(2, AiModelSettingsVersion::query()->count());

        // Reloaded, the form carries the newer version and saves.
        $this->edit($override)
            ->assertFormSet(['model' => 'quick'])
            ->fillForm(['temperature' => 0.4])
            ->call('save')
            ->assertRedirect(AiModelOverrideResource::getUrl('edit', ['record' => $override]));

        $this->assertSame('quick', $override->refresh()->model);
        $this->assertSame(0.4, $override->temperature);
    }

    public function test_a_stale_create_form_does_not_undo_a_newer_save(): void
    {
        $forms = array_map(fn (): mixed => Livewire::actingAs($this->staff())
            ->test(CreateAiModelOverride::class)
            ->set('data.key', self::KEY), range(1, 2));

        // The select refuses the task once it has a row; the loaded version covers a save that lands after that check.
        $forms[1]->assertFormSet(['loaded_version' => 0]);
        $forms[0]->fillForm(['model' => 'senior'])->call('create')->assertHasNoFormErrors();
        $forms[1]->fillForm(['model' => 'quick', 'fallback' => null])->call('create')->assertNoRedirect();

        $this->assertSame('senior', AiModelOverride::query()->sole()->model);
        $this->assertSame(1, AiModelSettingsVersion::query()->count());
    }

    public function test_the_page_says_why_an_override_is_not_applied(): void
    {
        $override = $this->save(['model' => 'senior']);
        $this->registerTask(['junior', 'quick']);

        $this->edit($override)
            ->assertSee(__('magic-starter::admin_ai.models.notices.not_applied', [
                'reasons' => AiModelSettingsRefusal::MODEL_NOT_ALLOWED->message(),
            ]));
    }

    public function test_the_page_of_an_orphaned_task_says_so(): void
    {
        $this->edit($this->row('gone.task', 'junior'))
            ->assertSee(__('magic-starter::admin_ai.models.notices.orphaned'));
    }

    public function test_the_reset_action_returns_to_the_code_defaults_and_disappears(): void
    {
        Event::fake([AdminActionPerformed::class]);
        $override = $this->save(['model' => 'senior']);

        $this->edit($override)
            ->callAction('reset')
            ->assertRedirect(AiModelOverrideResource::getUrl('edit', ['record' => $override]));

        $this->assertNull($override->refresh()->model);
        Event::assertDispatched(
            AdminActionPerformed::class,
            static fn (AdminActionPerformed $event): bool => $event->action === 'ai_model.reset',
        );

        $this->edit($override)
            ->assertActionHidden('reset')
            ->assertFormSet(['model' => 'junior', 'fallback' => 'quick', 'max_tokens' => 1500]);
    }

    public function test_the_history_shows_who_changed_what_and_restores_an_earlier_version(): void
    {
        Event::fake([AdminActionPerformed::class]);
        $override = $this->save(['model' => 'senior']);
        $this->save(['model' => 'quick', 'fallback' => null]);
        [$first, $latest] = AiModelSettingsVersion::query()->orderBy('version')->get()->all();

        $this->versions($override)
            ->assertCanSeeTableRecords([$latest, $first], inOrder: true)
            ->assertTableColumnStateSet('changedBy.email', 'staff@example.com', $first)
            ->assertTableActionHidden('restore', $latest)
            ->callTableAction('restore', $first)
            ->assertRedirect(AiModelOverrideResource::getUrl('edit', ['record' => $override]));

        $this->assertSame('senior', $override->refresh()->model);
        $this->assertSame(3, AiModelSettingsVersion::query()->count());
        Event::assertDispatched(
            AdminActionPerformed::class,
            static fn (AdminActionPerformed $event): bool => $event->action === 'ai_model.restored'
                && $event->subject?->is($override) === true,
        );
    }

    public function test_a_refused_restore_is_a_notification_and_changes_nothing(): void
    {
        $override = $this->save(['model' => 'senior']);
        $this->save(['model' => 'quick', 'fallback' => null]);
        $this->registerTask(['junior', 'quick']);

        $this->versions($override)
            ->callTableAction('restore', AiModelSettingsVersion::query()->where('version', 1)->sole());

        FilamentNotification::assertNotified(
            FilamentNotification::make()->danger()->title(AiModelSettingsRefusal::MODEL_NOT_ALLOWED->message()),
        );
        $this->assertSame('quick', $override->refresh()->model);
    }

    public function test_a_reset_is_listed_in_the_history(): void
    {
        $override = $this->save();
        app(ResetsAiModelSettings::class)->reset($this->staff(), $override);

        $this->versions($override)
            ->assertSee(__('magic-starter::admin_ai.models.changes.reset'))
            ->assertTableActionVisible('restore', AiModelSettingsVersion::query()->where('version', 1)->sole());
    }

    public function test_restoring_a_reset_version_says_the_task_returns_to_its_code_defaults(): void
    {
        $override = $this->save(['model' => 'senior']);
        app(ResetsAiModelSettings::class)->reset($this->staff(), $override);
        $this->save(['model' => 'quick', 'fallback' => null]);

        $this->versions($override)
            ->mountTableAction('restore', AiModelSettingsVersion::query()->where('version', 2)->sole())
            ->assertMountedActionModalSee(__('magic-starter::admin_ai.models.actions.reset.description'));
    }

    private function assertStaleFormNotified(): void
    {
        FilamentNotification::assertNotified(
            FilamentNotification::make()->danger()
                ->title(__('magic-starter::admin_ai.models.refusals.changed_since_loaded')),
        );
    }

    /**
     * @param  list<string>  $allowed
     */
    private function registerTask(array $allowed, ?float $maxTemperature = 2.0): void
    {
        $registry = new ModelRegistry;
        $registry->define(
            self::KEY,
            'Photo estimate',
            $allowed,
            new ModelSettings('junior', 'quick', 1500),
            $maxTemperature,
        );

        $this->app->instance(ModelRegistry::class, $registry);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function save(array $input = []): AiModelOverride
    {
        return app(SavesAiModelSettings::class)->save($this->staff(), [
            'key' => self::KEY,
            'model' => 'junior',
            'fallback' => 'quick',
            'max_tokens' => 900,
            'temperature' => null,
            ...$input,
        ]);
    }

    private function row(string $key, ?string $model): AiModelOverride
    {
        return AiModelOverride::query()->create([
            'key' => $key,
            'model' => $model,
            'max_tokens' => $model === null ? null : 900,
        ]);
    }

    private function edit(AiModelOverride $override): mixed
    {
        return Livewire::actingAs($this->staff())
            ->test(EditAiModelOverride::class, ['record' => $override->getKey()]);
    }

    private function versions(AiModelOverride $override): mixed
    {
        return Livewire::actingAs($this->staff())->test(VersionsRelationManager::class, [
            'ownerRecord' => $override,
            'pageClass' => EditAiModelOverride::class,
        ]);
    }

    private function staff(): ConcreteAdminUser
    {
        config()->set('magic-starter.admin.emails', ['staff@example.com']);

        return $this->user('staff@example.com');
    }

    private function user(string $email): ConcreteAdminUser
    {
        return ConcreteAdminUser::query()->firstOrCreate(['email' => $email], [
            'name' => 'Somebody',
            'password' => 'secret',
            'email_verified_at' => Carbon::now(),
        ]);
    }
}
