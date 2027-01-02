<?php

namespace AnilcanCakir\MagicStarter\Tests\Filament;

use AnilcanCakir\MagicStarter\Enums\RemoteSwitchState;
use AnilcanCakir\MagicStarter\Events\AdminActionPerformed;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Filament\MagicStarterPlugin;
use AnilcanCakir\MagicStarter\Filament\Resources\RemoteSwitches\Pages\CreateRemoteSwitch;
use AnilcanCakir\MagicStarter\Filament\Resources\RemoteSwitches\Pages\EditRemoteSwitch;
use AnilcanCakir\MagicStarter\Filament\Resources\RemoteSwitches\Pages\ListRemoteSwitches;
use AnilcanCakir\MagicStarter\Filament\Resources\RemoteSwitches\RelationManagers\ChangesRelationManager;
use AnilcanCakir\MagicStarter\Filament\Resources\RemoteSwitches\RemoteSwitchResource;
use AnilcanCakir\MagicStarter\Models\RemoteSwitch;
use AnilcanCakir\MagicStarter\Models\RemoteSwitchChange;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitchRegistry;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteAdminUser;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Panel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

/**
 * The panel side of a switch: staff turn one off and on through the contract, read its history,
 * and see a key the host no longer registers without being able to change it.
 *
 * The feature is on while the application boots, because the resource's routes are registered then.
 */
class RemoteSwitchResourceTest extends FilamentTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('magic-starter.features', [Features::remoteSwitches()]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $registry = app(RemoteSwitchRegistry::class);
        $registry->define(key: 'photo_upload', label: 'Photo upload', failClosed: true);
        $registry->define(key: 'comments', label: 'Comments', failClosed: false);
    }

    public function test_the_resource_is_mounted_only_with_the_feature(): void
    {
        config()->set('magic-starter.features', []);
        $off = Panel::make()->id('switches-off')->plugin(MagicStarterPlugin::make());

        config()->set('magic-starter.features', [Features::remoteSwitches()]);
        $on = Panel::make()->id('switches-on')->plugin(MagicStarterPlugin::make());
        $dropped = Panel::make()->id('switches-dropped')->plugin(
            MagicStarterPlugin::make()->withoutResources(['remote_switches']),
        );

        $this->assertNotContains(RemoteSwitchResource::class, $off->getResources());
        $this->assertContains(RemoteSwitchResource::class, $on->getResources());
        $this->assertNotContains(RemoteSwitchResource::class, $dropped->getResources());
    }

    public function test_a_non_staff_user_reaches_no_page_that_changes_a_switch(): void
    {
        $switch = $this->store('photo_upload', RemoteSwitchState::OFF);
        $urls = [
            RemoteSwitchResource::getUrl('index'),
            RemoteSwitchResource::getUrl('create'),
            RemoteSwitchResource::getUrl('edit', ['record' => $switch]),
        ];

        $this->actingAs($this->staff());

        foreach ($urls as $url) {
            $this->get($url)->assertOk();
        }

        $this->actingAs(ConcreteAdminUser::query()->create([
            'name' => 'Customer',
            'email' => 'customer@example.com',
            'password' => 'secret',
            'email_verified_at' => Carbon::now(),
        ]));

        foreach ($urls as $url) {
            $this->get($url)->assertForbidden();
        }
    }

    public function test_staff_turn_a_switch_off_for_a_platform_and_a_build_range(): void
    {
        Event::fake([AdminActionPerformed::class]);
        $staff = $this->staff();

        Livewire::actingAs($staff)->test(CreateRemoteSwitch::class)
            ->fillForm(['key' => 'photo_upload', 'state' => 'off_for_platforms'])
            ->fillForm([
                'platforms' => ['ios'],
                'min_build' => 10,
                'max_build' => 20,
                'reason.en' => 'Back soon.',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $switch = RemoteSwitch::query()->sole();
        $this->assertSame(RemoteSwitchState::OFF_FOR_PLATFORMS, $switch->state);
        $this->assertSame(['ios'], $switch->platforms);
        $this->assertSame([10, 20], [$switch->min_build, $switch->max_build]);
        $this->assertSame(['en' => 'Back soon.'], $switch->reason);
        $this->assertTrue(RemoteSwitchChange::query()->sole()->actor->is($staff));

        Event::assertDispatched(
            AdminActionPerformed::class,
            static fn (AdminActionPerformed $event): bool => $event->action === 'remote_switch.updated',
        );
    }

    public function test_the_form_refuses_a_platform_rule_that_matches_nobody(): void
    {
        $page = Livewire::actingAs($this->staff())->test(CreateRemoteSwitch::class)
            ->fillForm(['key' => 'photo_upload', 'state' => 'off_for_platforms'])
            ->call('create')
            ->assertHasFormErrors(['platforms' => 'required']);

        $page->fillForm(['platforms' => ['ios'], 'min_build' => 9, 'max_build' => 8])
            ->call('create')
            ->assertHasFormErrors(['max_build']);

        $page->fillForm(['min_build' => null])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(8, RemoteSwitch::query()->sole()->max_build);
    }

    public function test_the_create_page_offers_the_switches_that_are_on(): void
    {
        $this->store('photo_upload', RemoteSwitchState::OFF);
        $this->store('comments', RemoteSwitchState::ON);

        Livewire::actingAs($this->staff())->test(CreateRemoteSwitch::class)
            ->assertFormFieldExists('key', checkFieldUsing: static fn (Select $field): bool => $field->getOptions()
                === ['comments' => 'Comments'])
            ->fillForm(['key' => 'comments', 'state' => 'off'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(2, RemoteSwitch::query()->count());
    }

    public function test_staff_turn_a_switch_back_on(): void
    {
        $switch = $this->store('photo_upload', RemoteSwitchState::OFF);

        Livewire::actingAs($this->staff())->test(EditRemoteSwitch::class, ['record' => $switch->getKey()])
            ->fillForm(['state' => 'on'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(RemoteSwitchState::ON, $switch->refresh()->state);
        $this->assertSame('off', RemoteSwitchChange::query()->sole()->old_state['state']);
    }

    public function test_a_stale_edit_form_does_not_undo_another_persons_change(): void
    {
        $switch = $this->store('photo_upload', RemoteSwitchState::OFF_FOR_PLATFORMS, ['platforms' => ['ios']]);
        $stale = Livewire::actingAs($this->staff())->test(EditRemoteSwitch::class, ['record' => $switch->getKey()]);

        RemoteSwitch::query()->sole()->update(['state' => RemoteSwitchState::OFF, 'platforms' => null]);

        $stale->fillForm(['reason.en' => 'Back soon.'])->call('save');

        FilamentNotification::assertNotified(
            FilamentNotification::make()->danger()->title(
                (string) __('magic-starter::admin_switches.refusals.changed_since_loaded'),
            ),
        );
        $this->assertSame(RemoteSwitchState::OFF, $switch->refresh()->state);
    }

    public function test_a_stale_create_form_does_not_undo_another_persons_change(): void
    {
        $stale = Livewire::actingAs($this->staff())->test(CreateRemoteSwitch::class)
            ->assertFormSet(['loaded_rule_hash' => (new RemoteSwitch(['state' => RemoteSwitchState::ON]))->rule()->hash()])
            ->fillForm(['key' => 'photo_upload', 'state' => 'off_for_platforms'])
            ->fillForm(['platforms' => ['ios']]);

        $switch = $this->store('photo_upload', RemoteSwitchState::OFF);

        $stale->call('create')->assertHasFormErrors(['key']);

        $this->assertSame(RemoteSwitchState::OFF, $switch->refresh()->state);
    }

    public function test_moving_from_platforms_to_all_clients_drops_the_range(): void
    {
        $switch = $this->store('photo_upload', RemoteSwitchState::OFF_FOR_PLATFORMS, [
            'platforms' => ['ios'],
            'min_build' => 10,
        ]);

        Livewire::actingAs($this->staff())->test(EditRemoteSwitch::class, ['record' => $switch->getKey()])
            ->fillForm(['state' => 'off'])
            ->assertFormFieldIsHidden('platforms')
            ->call('save')
            ->assertHasNoFormErrors();

        $switch->refresh();
        $this->assertSame(RemoteSwitchState::OFF, $switch->state);
        $this->assertNull($switch->platforms);
        $this->assertNull($switch->min_build);
    }

    public function test_an_orphaned_key_is_listed_and_cannot_be_changed(): void
    {
        $known = $this->store('photo_upload', RemoteSwitchState::OFF);
        $orphan = $this->store('retired', RemoteSwitchState::OFF);

        Livewire::actingAs($this->staff())->test(ListRemoteSwitches::class)
            ->assertCanSeeTableRecords([$known, $orphan])
            ->assertTableColumnStateSet('status', 'Off for everyone', $known)
            ->assertTableColumnStateSet('status', 'Orphaned', $orphan);

        Livewire::actingAs($this->staff())->test(EditRemoteSwitch::class, ['record' => $orphan->getKey()])
            ->assertFormFieldIsDisabled('state')
            ->call('save');

        FilamentNotification::assertNotified(
            FilamentNotification::make()->danger()->title(
                (string) __('magic-starter::admin_switches.refusals.unknown_key', ['key' => 'retired']),
            ),
        );
        $this->assertSame(0, RemoteSwitchChange::query()->count());
    }

    public function test_the_status_filter_leaves_an_orphaned_row_out_of_its_stored_state(): void
    {
        $off = $this->store('photo_upload', RemoteSwitchState::OFF);
        $on = $this->store('comments', RemoteSwitchState::ON);
        $orphan = $this->store('retired', RemoteSwitchState::OFF);

        Livewire::actingAs($this->staff())->test(ListRemoteSwitches::class)
            ->filterTable('status', 'off')
            ->assertCanSeeTableRecords([$off])
            ->assertCanNotSeeTableRecords([$on, $orphan])
            ->filterTable('status', 'on')
            ->assertCanSeeTableRecords([$on])
            ->assertCanNotSeeTableRecords([$off, $orphan]);
    }

    public function test_the_orphaned_filter_shows_only_the_keys_the_host_no_longer_registers(): void
    {
        $off = $this->store('photo_upload', RemoteSwitchState::OFF);
        $orphan = $this->store('retired', RemoteSwitchState::OFF);

        Livewire::actingAs($this->staff())->test(ListRemoteSwitches::class)
            ->filterTable('status', 'orphaned')
            ->assertCanSeeTableRecords([$orphan])
            ->assertCanNotSeeTableRecords([$off]);
    }

    public function test_turning_several_switches_off_writes_one_history_row_each_for_the_acting_staff(): void
    {
        $staff = $this->staff();
        $photos = $this->store('photo_upload', RemoteSwitchState::ON);
        $comments = $this->store('comments', RemoteSwitchState::ON);

        Livewire::actingAs($staff)->test(ListRemoteSwitches::class)
            ->callTableBulkAction('turnOff', [$photos, $comments])
            ->assertNotified(FilamentNotification::make()->success()->title(
                (string) trans_choice('magic-starter::admin_switches.bulk.turn_off.done', 2, ['count' => 2]),
            ));

        $this->assertSame(RemoteSwitchState::OFF, $photos->refresh()->state);
        $this->assertSame(RemoteSwitchState::OFF, $comments->refresh()->state);
        $changes = RemoteSwitchChange::query()->get();
        $this->assertCount(2, $changes);
        $this->assertTrue($changes->every(static fn (RemoteSwitchChange $change): bool => $change->actor->is($staff)));
    }

    public function test_turning_a_switch_on_clears_its_platforms_builds_and_reason(): void
    {
        $switch = $this->store('photo_upload', RemoteSwitchState::OFF_FOR_PLATFORMS, [
            'platforms' => ['ios'],
            'min_build' => 10,
            'reason' => ['en' => 'Back soon.'],
        ]);

        Livewire::actingAs($this->staff())->test(ListRemoteSwitches::class)
            ->callTableBulkAction('turnOn', [$switch]);

        $switch->refresh();
        $this->assertSame(RemoteSwitchState::ON, $switch->state);
        $this->assertNull($switch->platforms);
        $this->assertNull($switch->min_build);
        $this->assertEmpty($switch->reason);
        $this->assertSame(1, RemoteSwitchChange::query()->count());
    }

    public function test_a_switch_already_in_the_target_state_gets_no_history_row_and_keeps_its_reason(): void
    {
        $switch = $this->store('photo_upload', RemoteSwitchState::OFF, ['reason' => ['en' => 'Back soon.']]);

        Livewire::actingAs($this->staff())->test(ListRemoteSwitches::class)
            ->callTableBulkAction('turnOff', [$switch])
            ->assertNotified(FilamentNotification::make()->warning()->title(
                (string) __('magic-starter::admin_switches.bulk.turn_off.unchanged'),
            )->body((string) __('magic-starter::admin_switches.bulk.turn_off.unchanged_body')));

        $this->assertSame(['en' => 'Back soon.'], $switch->refresh()->reason);
        $this->assertSame(0, RemoteSwitchChange::query()->count());
    }

    public function test_an_orphaned_row_among_the_selected_ones_is_not_changed(): void
    {
        $known = $this->store('photo_upload', RemoteSwitchState::OFF);
        $orphan = $this->store('retired', RemoteSwitchState::OFF);

        Livewire::actingAs($this->staff())->test(ListRemoteSwitches::class)
            ->callTableBulkAction('turnOn', [$known, $orphan]);

        $this->assertSame(RemoteSwitchState::ON, $known->refresh()->state);
        $this->assertSame(RemoteSwitchState::OFF, $orphan->refresh()->state);
        $this->assertSame(1, RemoteSwitchChange::query()->count());
    }

    public function test_a_switch_changed_after_the_confirmation_opened_is_refused_by_name_and_nothing_is_changed(): void
    {
        $comments = $this->store('comments', RemoteSwitchState::OFF);
        $photos = $this->store('photo_upload', RemoteSwitchState::OFF_FOR_PLATFORMS, ['platforms' => ['ios']]);

        $open = Livewire::actingAs($this->staff())->test(ListRemoteSwitches::class)
            ->mountTableBulkAction('turnOn', [$comments, $photos]);

        RemoteSwitch::query()->where('key', 'photo_upload')->sole()->update([
            'state' => RemoteSwitchState::OFF,
            'platforms' => null,
            'reason' => ['en' => 'Incident.'],
        ]);

        $open->callMountedTableBulkAction()->assertNotified(FilamentNotification::make()->danger()->title(
            (string) __('magic-starter::admin_switches.bulk.refused', [
                'switch' => 'Photo upload',
                'reason' => (string) __('magic-starter::admin_switches.refusals.changed_since_loaded'),
            ]),
        ));

        $this->assertSame(['en' => 'Incident.'], $photos->refresh()->reason);
        $this->assertSame(RemoteSwitchState::OFF, $comments->refresh()->state);
        $this->assertSame(0, RemoteSwitchChange::query()->count());
    }

    public function test_a_switch_that_left_the_filtered_status_meanwhile_is_refused_and_not_left_out(): void
    {
        $comments = $this->store('comments', RemoteSwitchState::ON);
        $photos = $this->store('photo_upload', RemoteSwitchState::ON);

        $open = Livewire::actingAs($this->staff())->test(ListRemoteSwitches::class)
            ->filterTable('status', RemoteSwitchState::ON->value)
            ->mountTableBulkAction('turnOff', [$comments, $photos]);

        RemoteSwitch::query()->where('key', 'photo_upload')->sole()->update([
            'state' => RemoteSwitchState::OFF_FOR_PLATFORMS,
            'platforms' => ['ios'],
        ]);

        $open->callMountedTableBulkAction()->assertNotified(FilamentNotification::make()->danger()->title(
            (string) __('magic-starter::admin_switches.bulk.refused', [
                'switch' => 'Photo upload',
                'reason' => (string) __('magic-starter::admin_switches.refusals.changed_since_loaded'),
            ]),
        ));

        $this->assertSame(RemoteSwitchState::ON, $comments->refresh()->state);
        $this->assertSame(RemoteSwitchState::OFF_FOR_PLATFORMS, $photos->refresh()->state);
    }

    public function test_a_switch_that_left_the_target_state_meanwhile_is_refused_too(): void
    {
        $comments = $this->store('comments', RemoteSwitchState::ON);
        $photos = $this->store('photo_upload', RemoteSwitchState::OFF);

        $open = Livewire::actingAs($this->staff())->test(ListRemoteSwitches::class)
            ->mountTableBulkAction('turnOff', [$comments, $photos]);

        RemoteSwitch::query()->where('key', 'photo_upload')->sole()->update(['state' => RemoteSwitchState::ON]);

        $open->callMountedTableBulkAction()->assertNotified(FilamentNotification::make()->danger()->title(
            (string) __('magic-starter::admin_switches.bulk.refused', [
                'switch' => 'Photo upload',
                'reason' => (string) __('magic-starter::admin_switches.refusals.changed_since_loaded'),
            ]),
        ));

        $this->assertSame(RemoteSwitchState::ON, $comments->refresh()->state);
        $this->assertSame(RemoteSwitchState::ON, $photos->refresh()->state);
    }

    public function test_the_confirmation_leaves_out_a_switch_that_keeps_its_state(): void
    {
        $photos = $this->store('photo_upload', RemoteSwitchState::ON);
        $comments = $this->store('comments', RemoteSwitchState::OFF);

        Livewire::actingAs($this->staff())->test(ListRemoteSwitches::class)
            ->mountTableBulkAction('turnOff', [$photos, $comments])
            ->assertMountedActionModalSee('Photo upload')
            ->assertMountedActionModalDontSee('Comments');
    }

    public function test_the_confirmation_names_the_selected_switches(): void
    {
        $photos = $this->store('photo_upload', RemoteSwitchState::ON);
        $comments = $this->store('comments', RemoteSwitchState::ON);

        Livewire::actingAs($this->staff())->test(ListRemoteSwitches::class)
            ->mountTableBulkAction('turnOff', [$photos, $comments])
            ->assertMountedActionModalSee([
                'Photo upload',
                'Comments',
                (string) __('magic-starter::admin_switches.bulk.turn_off.heading'),
            ]);
    }

    public function test_the_history_tab_shows_who_changed_what(): void
    {
        $staff = $this->staff();
        $switch = $this->store('photo_upload', RemoteSwitchState::OFF);
        $change = RemoteSwitchChange::query()->create([
            'key' => 'photo_upload',
            'changed_by' => $staff->getKey(),
            'old_state' => ['state' => 'on'],
            'new_state' => [
                'state' => 'off_for_platforms',
                'platforms' => ['ios', 'web'],
                'min_build' => 10,
                'max_build' => null,
                'reason' => ['en' => 'Back soon.'],
            ],
        ]);
        $other = RemoteSwitchChange::query()->create([
            'key' => 'comments',
            'changed_by' => null,
            'old_state' => ['state' => 'on'],
            'new_state' => ['state' => 'off'],
        ]);

        Livewire::actingAs($staff)->test(ChangesRelationManager::class, [
            'ownerRecord' => $switch,
            'pageClass' => EditRemoteSwitch::class,
        ])
            ->assertCanSeeTableRecords([$change])
            ->assertCanNotSeeTableRecords([$other])
            ->assertTableColumnStateSet('actor', 'Staff', $change)
            ->assertTableColumnStateSet('old_state', 'On', $change)
            ->assertTableColumnStateSet(
                'new_state',
                'Off for chosen platforms: iOS, Web, builds from 10',
                $change,
            )
            ->assertSee('Back soon.');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function store(string $key, RemoteSwitchState $state, array $attributes = []): RemoteSwitch
    {
        return RemoteSwitch::query()->create(['key' => $key, 'state' => $state, ...$attributes]);
    }

    private function staff(): ConcreteAdminUser
    {
        config()->set('magic-starter.admin.emails', ['staff@example.com']);

        return ConcreteAdminUser::query()->firstOrCreate(['email' => 'staff@example.com'], [
            'name' => 'Staff',
            'password' => 'secret',
            'email_verified_at' => Carbon::now(),
        ]);
    }
}
