<?php

namespace AnilcanCakir\MagicStarter\Tests\Filament;

use AnilcanCakir\MagicStarter\Contracts\UpdatesMinimumBuilds;
use AnilcanCakir\MagicStarter\Enums\ReleaseStatus;
use AnilcanCakir\MagicStarter\Events\AdminActionPerformed;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Filament\MagicStarterPlugin;
use AnilcanCakir\MagicStarter\Filament\Resources\AppReleases\AppReleaseResource;
use AnilcanCakir\MagicStarter\Filament\Resources\AppReleases\Pages\CreateAppRelease;
use AnilcanCakir\MagicStarter\Filament\Resources\AppReleases\Pages\EditAppRelease;
use AnilcanCakir\MagicStarter\Filament\Resources\AppReleases\Pages\ListAppReleases;
use AnilcanCakir\MagicStarter\Models\AppRelease;
use AnilcanCakir\MagicStarter\Models\ReleaseMinimumBuildChange;
use AnilcanCakir\MagicStarter\Support\ReleaseFeed;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteAdminUser;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Panel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

/**
 * Staff curate app releases in the panel; clients read the published ones from the public feed.
 *
 * The releases feature is on while the application boots, because both the resource's
 * routes and the package's `GET releases` route are registered at that moment; the
 * "feature off" case builds its own panel the way PluginTest does.
 */
class AppReleaseResourceTest extends FilamentTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('magic-starter.route_prefix', 'api/v1');
        $app['config']->set('magic-starter.features', [Features::releases()]);
    }

    public function test_the_resource_is_mounted_only_with_the_releases_feature(): void
    {
        config()->set('magic-starter.features', []);
        $off = Panel::make()->id('releases-off')->plugin(MagicStarterPlugin::make());

        config()->set('magic-starter.features', [Features::releases()]);
        $on = Panel::make()->id('releases-on')->plugin(MagicStarterPlugin::make());

        $this->assertNotContains(AppReleaseResource::class, $off->getResources());
        $this->assertContains(AppReleaseResource::class, $on->getResources());
    }

    public function test_the_resource_enumerates_index_create_and_edit(): void
    {
        $this->assertSame(['index', 'create', 'edit'], array_keys(AppReleaseResource::getPages()));
    }

    public function test_a_user_outside_the_panel_gate_cannot_reach_the_list(): void
    {
        $this->actingAs($this->staff())->get('/admin/app-releases')->assertOk();
        $this->actingAs($this->user('member@example.com'))->get('/admin/app-releases')->assertForbidden();
    }

    public function test_the_navigation_labels_resolve_in_english_and_turkish(): void
    {
        app()->setLocale('en');
        $this->assertSame('Releases', AppReleaseResource::getNavigationLabel());
        $this->assertSame('release', AppReleaseResource::getModelLabel());

        app()->setLocale('tr');
        $this->assertSame('Sürümler', AppReleaseResource::getNavigationLabel());
        $this->assertSame('sürüm', AppReleaseResource::getModelLabel());
    }

    public function test_the_list_is_newest_first_and_offers_no_bulk_action(): void
    {
        $older = $this->release('1.0.0', now()->subDays(2));
        $newer = $this->release('1.1.0', now()->subDay());

        $list = Livewire::actingAs($this->staff())->test(ListAppReleases::class)
            ->assertCanSeeTableRecords([$newer, $older], inOrder: true);

        $this->assertSame([], $list->instance()->getTable()->getBulkActions());
    }

    public function test_creating_with_english_only_stores_a_list_and_the_feed_fills_turkish_from_it(): void
    {
        Event::fake([AdminActionPerformed::class]);

        Livewire::actingAs($this->staff())->test(CreateAppRelease::class)
            ->fillForm([
                'version' => '1.2.0',
                'status' => ReleaseStatus::PUBLISHED->value,
                'ios_build' => 42,
                'items' => [
                    ['type' => 'new', 'text' => ['en' => 'Dark mode']],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $raw = (string) DB::table('app_releases')->where('version', '1.2.0')->value('items');

        $this->assertStringContainsString('"type":"new"', $raw);
        $this->assertTrue(array_is_list(json_decode($raw, true)));
        $this->assertSame([['type' => 'new', 'text' => ['en' => 'Dark mode']]], json_decode($raw, true));

        Event::assertDispatched(
            AdminActionPerformed::class,
            static fn (AdminActionPerformed $event): bool => $event->action === 'release.created',
        );

        $this->getJson('/api/v1/releases')
            ->assertOk()
            ->assertJsonPath('data.0.version', '1.2.0')
            ->assertJsonPath('data.0.items.0.text.en', 'Dark mode')
            ->assertJsonPath('data.0.items.0.text.tr', 'Dark mode');
    }

    public function test_a_duplicate_version_is_refused_without_writing(): void
    {
        $this->release('1.0.0', now()->subDay());

        Livewire::actingAs($this->staff())->test(CreateAppRelease::class)
            ->fillForm([
                'version' => '1.0.0',
                'status' => ReleaseStatus::DRAFT->value,
                'items' => [
                    ['type' => 'fixed', 'text' => ['en' => 'A crash']],
                ],
            ])
            ->call('create');

        FilamentNotification::assertNotified(
            FilamentNotification::make()->danger()->title(
                (string) __('validation.unique', ['attribute' => 'version']),
            ),
        );
        $this->assertSame(1, AppRelease::query()->count());
    }

    public function test_the_edit_form_hydrates_the_items_and_saves_a_reorder_as_a_list(): void
    {
        Event::fake([AdminActionPerformed::class]);

        $release = $this->release('1.0.0', now()->subDay(), [
            ['type' => 'new', 'text' => ['en' => 'First', 'tr' => 'Birinci']],
            ['type' => 'fixed', 'text' => ['en' => 'Second']],
        ]);

        $edit = Livewire::actingAs($this->staff())->test(EditAppRelease::class, ['record' => $release->getKey()])
            ->assertFormSet(static function (array $state): void {
                $items = array_values($state['items']);

                self::assertSame('new', $items[0]['type']);
                self::assertSame(['en' => 'First', 'tr' => 'Birinci'], $items[0]['text']);
                self::assertSame('fixed', $items[1]['type']);
            });

        // The state a drag-and-drop reorder leaves: the same keyed items in a new order.
        $edit->set('data.items', array_reverse($edit->get('data.items'), preserve_keys: true))
            ->call('save')
            ->assertHasNoFormErrors();

        $stored = $release->refresh()->items;

        $this->assertTrue(array_is_list($stored));
        $this->assertSame(['fixed', 'new'], array_column($stored, 'type'));
        $this->assertSame('First', $stored[1]['text']['en']);

        Event::assertDispatched(
            AdminActionPerformed::class,
            static fn (AdminActionPerformed $event): bool => $event->action === 'release.updated'
                && $event->subject?->is($release) === true,
        );
    }

    public function test_the_form_marks_every_locale_required_only_for_a_published_release(): void
    {
        config()->set('magic-starter.releases.require_all_locales', true);
        $undo = Repeater::fake();

        Livewire::actingAs($this->staff())->test(CreateAppRelease::class)
            ->assertFormFieldExists('items.0.text.tr', static fn (TextInput $field): bool => ! $field->isRequired())
            ->fillForm(['status' => ReleaseStatus::PUBLISHED->value])
            ->assertFormFieldExists('items.0.text.tr', static fn (TextInput $field): bool => $field->isRequired())
            ->fillForm(['status' => ReleaseStatus::DRAFT->value])
            ->assertFormFieldExists('items.0.text.tr', static fn (TextInput $field): bool => ! $field->isRequired());

        $undo();
    }

    public function test_the_form_leaves_the_other_locales_optional_while_the_rule_is_off(): void
    {
        $undo = Repeater::fake();

        Livewire::actingAs($this->staff())->test(CreateAppRelease::class)
            ->fillForm(['status' => ReleaseStatus::PUBLISHED->value])
            ->assertFormFieldExists('items.0.text.tr', static fn (TextInput $field): bool => ! $field->isRequired());

        $undo();
    }

    public function test_publishing_a_draft_with_a_gap_shows_the_message_beside_the_empty_field(): void
    {
        config()->set('magic-starter.releases.require_all_locales', true);
        $release = $this->release('1.0.0', now()->subDay(), [
            ['type' => 'new', 'text' => ['en' => 'First', 'tr' => 'Birinci']],
            ['type' => 'fixed', 'text' => ['en' => 'Second']],
        ]);
        $release->update(['status' => ReleaseStatus::DRAFT]);

        $edit = Livewire::actingAs($this->staff())->test(EditAppRelease::class, ['record' => $release->getKey()]);
        [$first, $second] = array_keys($edit->get('data.items'));

        $edit->fillForm(['status' => ReleaseStatus::PUBLISHED->value])
            ->call('save')
            ->assertHasFormErrors(["items.{$second}.text.tr" => 'required'])
            ->assertHasNoFormErrors(["items.{$first}.text.tr"]);
        $this->assertSame(ReleaseStatus::DRAFT, $release->refresh()->status);

        $edit->fillForm(['status' => ReleaseStatus::DRAFT->value])
            ->call('save')
            ->assertHasNoFormErrors();
    }

    public function test_the_header_action_deletes_through_the_contract_and_the_feed_drops_the_row(): void
    {
        Event::fake([AdminActionPerformed::class]);

        $release = $this->release('1.0.0', now()->subDay());
        $this->getJson('/api/v1/releases')->assertJsonCount(1, 'data');

        Livewire::actingAs($this->staff())->test(EditAppRelease::class, ['record' => $release->getKey()])
            ->callAction('delete');

        $this->assertNull(AppRelease::query()->find($release->getKey()));
        $this->getJson('/api/v1/releases')->assertOk()->assertJsonCount(0, 'data');

        Event::assertDispatched(
            AdminActionPerformed::class,
            static fn (AdminActionPerformed $event): bool => $event->action === 'release.deleted',
        );
    }

    public function test_the_minimum_build_form_opens_on_the_values_clients_read_and_names_the_latest_builds(): void
    {
        config()->set('magic-starter.releases.minimum_build.ios', '40');
        $this->release('1.0.0', now()->subDay(), builds: [50, 60]);

        Livewire::actingAs($this->staff())->test(ListAppReleases::class)
            ->mountAction('minimumBuilds')
            ->assertSchemaStateSet([
                'ios' => 40,
                'android' => null,
            ])
            ->assertMountedActionModalSee([
                'Latest published build: 50',
                'Latest published build: 60',
            ]);
    }

    public function test_saving_the_minimum_build_form_writes_through_the_contract_and_keeps_the_history(): void
    {
        Event::fake([AdminActionPerformed::class]);
        $this->release('1.0.0', now()->subDay(), builds: [50, 60]);
        $staff = $this->staff();

        Livewire::actingAs($staff)->test(ListAppReleases::class)
            ->callAction('minimumBuilds', data: [
                'ios' => 45,
                'android' => null,
            ])
            ->assertHasNoActionErrors();

        $this->getJson('/api/v1/releases')->assertJsonPath('meta.minimum_build', ['ios' => 45, 'android' => null]);
        $this->assertSame($staff->getKey(), ReleaseMinimumBuildChange::query()->sole()->changed_by);

        Event::assertDispatched(
            AdminActionPerformed::class,
            static fn (AdminActionPerformed $event): bool => $event->action === 'release.minimum_builds_updated',
        );
    }

    public function test_a_stale_minimum_build_form_does_not_revert_the_platform_it_did_not_change(): void
    {
        $this->release('1.0.0', now()->subDay(), builds: [100, 100]);
        $staff = $this->staff();
        app(UpdatesMinimumBuilds::class)->update($staff, ['ios' => 80]);

        $form = Livewire::actingAs($staff)->test(ListAppReleases::class)
            ->mountAction('minimumBuilds');

        // Another operator raises iOS while this form is open.
        app(UpdatesMinimumBuilds::class)->update($staff, ['ios' => 100]);

        $form->setActionData(['android' => 55])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame(['ios' => 100, 'android' => 55], ReleaseFeed::minimumBuilds());
        $this->assertSame(3, ReleaseMinimumBuildChange::query()->count());
    }

    public function test_the_minimum_build_form_refuses_a_build_above_the_latest_published_one(): void
    {
        $this->release('1.0.0', now()->subDay(), builds: [50, 60]);

        Livewire::actingAs($this->staff())->test(ListAppReleases::class)
            ->callAction('minimumBuilds', data: [
                'ios' => 51,
                'android' => null,
            ]);

        FilamentNotification::assertNotified(
            FilamentNotification::make()->danger()->title(
                (string) __('magic-starter::admin_misc.releases.minimum_builds.refusals.above_latest', [
                    'platform' => 'iOS',
                    'latest' => 50,
                ]),
            ),
        );
        $this->assertSame(0, ReleaseMinimumBuildChange::query()->count());
    }

    public function test_the_minimum_build_form_is_labelled_in_english_and_turkish(): void
    {
        foreach (['en' => 'Minimum supported build', 'tr' => 'Desteklenen en düşük build'] as $locale => $label) {
            app()->setLocale($locale);

            Livewire::actingAs($this->staff())->test(ListAppReleases::class)
                ->assertActionHasLabel('minimumBuilds', $label);
        }
    }

    /**
     * @param  list<array{type: string, text: array<string, string>}>|null  $items
     * @param  array{0?: int, 1?: int}  $builds  The iOS and the Android build.
     */
    private function release(
        string $version,
        Carbon $publishedAt,
        ?array $items = null,
        array $builds = [],
    ): AppRelease {
        return AppRelease::query()->create([
            'version' => $version,
            'status' => ReleaseStatus::PUBLISHED,
            'published_at' => $publishedAt,
            'ios_build' => $builds[0] ?? null,
            'android_build' => $builds[1] ?? null,
            'items' => $items ?? [['type' => 'new', 'text' => ['en' => 'Something']]],
        ]);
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

    private function user(string $email): ConcreteAdminUser
    {
        return ConcreteAdminUser::query()->create([
            'name' => strstr($email, '@', true),
            'email' => $email,
            'password' => 'secret',
            'email_verified_at' => Carbon::now(),
        ]);
    }
}
