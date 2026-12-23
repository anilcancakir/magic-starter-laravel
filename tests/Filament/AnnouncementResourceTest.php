<?php

namespace AnilcanCakir\MagicStarter\Tests\Filament;

use AnilcanCakir\MagicStarter\Contracts\CreatesAnnouncements;
use AnilcanCakir\MagicStarter\Contracts\DeletesAnnouncements;
use AnilcanCakir\MagicStarter\Contracts\ResolvesAnnouncementAudience;
use AnilcanCakir\MagicStarter\Contracts\UpdatesAnnouncements;
use AnilcanCakir\MagicStarter\Events\AdminActionPerformed;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Filament\MagicStarterPlugin;
use AnilcanCakir\MagicStarter\Filament\Resources\Announcements\AnnouncementResource;
use AnilcanCakir\MagicStarter\Filament\Resources\Announcements\Pages\CreateAnnouncement;
use AnilcanCakir\MagicStarter\Filament\Resources\Announcements\Pages\EditAnnouncement;
use AnilcanCakir\MagicStarter\Filament\Resources\Announcements\Pages\ListAnnouncements;
use AnilcanCakir\MagicStarter\Filament\Resources\Announcements\Pages\ViewAnnouncement;
use AnilcanCakir\MagicStarter\Filament\Resources\Announcements\RelationManagers\ChangesRelationManager;
use AnilcanCakir\MagicStarter\Models\Announcement;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteAdminUser;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\SanctumServiceProvider;
use Livewire\Livewire;

/**
 * Staff publish, change and withdraw announcements in the panel.
 *
 * The feature is on while the application boots, because the resource's routes
 * and `GET announcements` are registered at that moment.
 */
class AnnouncementResourceTest extends FilamentTestCase
{
    protected function getPackageProviders($app): array
    {
        return [
            ...parent::getPackageProviders($app),
            // The feed reads the bearer through the Sanctum guard.
            SanctumServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('magic-starter.route_prefix', 'api/v1');
        $app['config']->set('magic-starter.features', [Features::announcements()]);
    }

    public function test_the_resource_is_mounted_only_with_the_feature(): void
    {
        config()->set('magic-starter.features', []);
        $off = Panel::make()->id('announcements-off')->plugin(MagicStarterPlugin::make());

        config()->set('magic-starter.features', [Features::announcements()]);
        $on = Panel::make()->id('announcements-on')->plugin(MagicStarterPlugin::make());

        $this->assertNotContains(AnnouncementResource::class, $off->getResources());
        $this->assertContains(AnnouncementResource::class, $on->getResources());
    }

    public function test_a_user_who_is_not_staff_reaches_no_page_and_writes_nothing(): void
    {
        $announcement = Announcement::factory()->create();
        $member = $this->user('member@example.com');
        $this->staff();

        $urls = [
            AnnouncementResource::getUrl('index'),
            AnnouncementResource::getUrl('create'),
            AnnouncementResource::getUrl('edit', ['record' => $announcement]),
            AnnouncementResource::getUrl('view', ['record' => $announcement]),
        ];

        foreach ($urls as $url) {
            $this->actingAs($this->staff())->get($url)->assertOk();
            $this->actingAs($member)->get($url)->assertForbidden();
        }

        foreach (['postJson', 'putJson', 'deleteJson'] as $method) {
            $this->{$method}('/api/v1/announcements', ['title' => ['en' => 'Mine']])->assertStatus(405);
        }

        $this->assertSame(1, Announcement::withTrashed()->count());
    }

    public function test_the_labels_resolve_in_english_and_turkish(): void
    {
        app()->setLocale('en');
        $this->assertSame('Announcements', AnnouncementResource::getNavigationLabel());

        app()->setLocale('tr');
        $this->assertSame('Duyurular', AnnouncementResource::getNavigationLabel());
    }

    public function test_creating_reaches_the_feed_and_the_audit_event(): void
    {
        Event::fake([AdminActionPerformed::class]);
        $staff = $this->staff();

        Livewire::actingAs($staff)->test(CreateAnnouncement::class)
            ->fillForm([
                'title' => ['en' => 'Maintenance'],
                'body' => ['en' => 'Back at six.'],
                'severity' => 'warning',
                'audience' => 'everyone',
                'platforms' => [],
                'starts_at' => now()->subHour()->toDateTimeString(),
                'ends_at' => now()->addHour()->toDateTimeString(),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame($staff->getKey(), Announcement::query()->sole()->created_by);
        $this->getJson('/api/v1/announcements')
            ->assertOk()
            ->assertJsonPath('data.0.title', 'Maintenance')
            ->assertJsonPath('data.0.dismissible', true);

        Event::assertDispatched(
            AdminActionPerformed::class,
            static fn (AdminActionPerformed $event): bool => $event->action === 'announcement.created',
        );
    }

    public function test_the_form_refuses_an_end_that_is_not_after_the_start(): void
    {
        Livewire::actingAs($this->staff())->test(CreateAnnouncement::class)
            ->fillForm([
                'title' => ['en' => 'Maintenance'],
                'body' => ['en' => 'Back at six.'],
                'starts_at' => '2027-01-10 05:00:00',
                'ends_at' => '2027-01-10 05:00:00',
            ])
            ->call('create')
            ->assertHasFormErrors(['ends_at']);

        $this->assertSame(0, Announcement::query()->count());
    }

    public function test_the_default_locale_has_its_inputs_although_it_is_not_a_supported_one(): void
    {
        config()->set('magic-starter.defaults.locale', 'fr');
        config()->set('magic-starter.supported_locales', ['en', 'tr']);

        Livewire::actingAs($this->staff())->test(CreateAnnouncement::class)
            ->assertFormFieldExists('title.fr', static fn (TextInput $input): bool => $input->isRequired())
            ->assertFormFieldExists('title.tr', static fn (TextInput $input): bool => ! $input->isRequired())
            ->fillForm([
                'title' => ['fr' => 'Entretien'],
                'body' => ['fr' => 'De retour bientôt.'],
                'starts_at' => '2027-01-10 05:00:00',
                'ends_at' => '2027-01-10 06:00:00',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(['fr' => 'Entretien'], Announcement::query()->sole()->title);
    }

    public function test_a_write_the_app_stops_is_not_audited_as_done(): void
    {
        Event::fake([AdminActionPerformed::class]);
        $announcement = Announcement::factory()->create();
        Announcement::updating(static fn (): bool => false);

        Livewire::actingAs($this->staff())->test(EditAnnouncement::class, ['record' => $announcement->getKey()])
            ->callAction('delete')
            ->assertNotified(__('magic-starter::admin_misc.announcements.stopped'));

        $this->assertNotSoftDeleted($announcement);
        Event::assertNotDispatched(AdminActionPerformed::class);
    }

    /**
     * The picker shows and reads the staff user's own timezone; an edit that
     * touches nothing must leave the stored instants where they were.
     */
    public function test_the_window_survives_an_edit_in_the_staff_timezone(): void
    {
        // A request boots the panel through its SetUpPanel middleware; a Livewire test skips it.
        config()->set('magic-starter.admin.timezone', 'Europe/Istanbul');
        Filament::bootCurrentPanel();
        $announcement = Announcement::factory()->create([
            'starts_at' => Carbon::parse('2027-01-10 05:00:15', 'UTC'),
            'ends_at' => Carbon::parse('2027-01-10 06:00:45', 'UTC'),
        ]);

        Livewire::actingAs($this->staff())->test(EditAnnouncement::class, ['record' => $announcement->getKey()])
            ->assertFormSet(['title.en' => $announcement->title['en']])
            ->assertSet('data.starts_at', '2027-01-10 08:00:15')
            ->fillForm(['title' => ['en' => 'Moved']])
            ->call('save')
            ->assertHasNoFormErrors();

        $announcement->refresh();
        $this->assertSame('Moved', $announcement->title['en']);
        $this->assertSame('2027-01-10T05:00:15Z', $announcement->starts_at->toIso8601ZuluString());
        $this->assertSame('2027-01-10T06:00:45Z', $announcement->ends_at->toIso8601ZuluString());
    }

    public function test_deleting_withdraws_the_notice_and_staff_can_still_read_it(): void
    {
        Event::fake([AdminActionPerformed::class]);
        $staff = $this->staff();
        $announcement = Announcement::factory()->create();

        Livewire::actingAs($staff)->test(EditAnnouncement::class, ['record' => $announcement->getKey()])
            ->callAction('delete');

        $this->assertSoftDeleted($announcement);
        $this->assertSame($staff->getKey(), $announcement->refresh()->updated_by);
        $this->getJson('/api/v1/announcements')->assertOk()->assertJsonCount(0, 'data');

        Event::assertDispatched(
            AdminActionPerformed::class,
            static fn (AdminActionPerformed $event): bool => $event->action === 'announcement.deleted',
        );

        Livewire::actingAs($staff)->test(ListAnnouncements::class)
            ->assertCanNotSeeTableRecords([$announcement])
            ->filterTable('trashed', true)
            ->assertCanSeeTableRecords([$announcement]);
        Livewire::actingAs($staff)->test(ViewAnnouncement::class, ['record' => $announcement->getKey()])
            ->assertOk()
            ->assertFormSet(['title.en' => $announcement->title['en']])
            ->assertSee('staff');
        $this->actingAs($staff)
            ->get(AnnouncementResource::getUrl('edit', ['record' => $announcement]))
            ->assertNotFound();
    }

    public function test_the_history_shows_newest_first_what_changed_and_who_changed_it(): void
    {
        config()->set('magic-starter.admin.timezone', 'Europe/Istanbul');
        Filament::bootCurrentPanel();
        $staff = $this->staff();
        $input = [
            'title' => ['en' => 'Maintenance'],
            'body' => ['en' => '<b>Back</b> at six.'],
            'severity' => 'info',
            'audience' => 'everyone',
            'platforms' => null,
            'dismissible' => true,
            'starts_at' => '2027-01-10 05:00:00',
            'ends_at' => '2027-01-10 06:00:00',
        ];
        $announcement = app(CreatesAnnouncements::class)->create($staff, $input);
        $other = app(CreatesAnnouncements::class)->create($staff, $input);
        app(UpdatesAnnouncements::class)->update($staff, $announcement, [
            ...$input,
            'title' => ['en' => 'Maintenance', 'tr' => 'Bakım'],
            'platforms' => ['ios'],
            'dismissible' => false,
            'ends_at' => '2027-01-10 07:00:00',
        ]);
        app(DeletesAnnouncements::class)->delete($staff, $announcement);
        [$created, $changed, $deleted] = $announcement->changes()->orderBy('id')->get()->all();

        Livewire::actingAs($staff)->test(ChangesRelationManager::class, [
            'ownerRecord' => $announcement,
            'pageClass' => ViewAnnouncement::class,
        ])
            ->assertCanSeeTableRecords([$deleted, $changed, $created], inOrder: true)
            ->assertCanNotSeeTableRecords($other->changes()->get())
            ->assertTableColumnStateSet('actor', 'staff', $changed)
            ->assertTableColumnStateSet('old_state', [
                'Title (TR): (no text)',
                'Platforms: All',
                'Users can dismiss it: Yes',
                'Ends at: Jan 10, 2027 9:00:00 AM',
            ], $changed)
            ->assertTableColumnStateSet('new_state', [
                'Title (TR): Bakım',
                'Platforms: iOS',
                'Users can dismiss it: No',
                'Ends at: Jan 10, 2027 10:00:00 AM',
            ], $changed)
            ->assertTableColumnStateSet('old_state', null, $created)
            ->assertTableColumnStateSet('new_state', null, $deleted)
            ->assertDontSeeHtml('<b>Back</b>');
    }

    public function test_the_history_names_a_change_smaller_than_a_minute_or_that_reads_alike(): void
    {
        config()->set('magic-starter.admin.timezone', 'UTC');
        $staff = $this->staff();
        $announcement = Announcement::factory()->create([
            'title' => ['en' => 'Maintenance'],
            'starts_at' => '2027-01-10 05:00:15',
            'ends_at' => '2027-01-10 06:00:00',
        ]);
        $before = $announcement->historyState();
        $announcement->update(['title' => ['en' => 'Maintenance', 'tr' => '-'], 'starts_at' => '2027-01-10 05:00:45']);
        $announcement->recordChange($staff, $before);

        Livewire::actingAs($staff)->test(ChangesRelationManager::class, [
            'ownerRecord' => $announcement,
            'pageClass' => EditAnnouncement::class,
        ])
            ->assertTableColumnStateSet('old_state', [
                'Title (TR): (no text)',
                'Starts at: Jan 10, 2027 5:00:15 AM',
            ], $announcement->changes()->sole())
            ->assertTableColumnStateSet('new_state', [
                'Title (TR): -',
                'Starts at: Jan 10, 2027 5:00:45 AM',
            ], $announcement->changes()->sole());
    }

    public function test_the_pages_of_a_live_and_a_withdrawn_announcement_carry_the_history(): void
    {
        $staff = $this->staff();
        $announcement = Announcement::factory()->create();

        $this->actingAs($staff)
            ->get(AnnouncementResource::getUrl('edit', ['record' => $announcement]))
            ->assertSeeLivewire(ChangesRelationManager::class);

        app(DeletesAnnouncements::class)->delete($staff, $announcement);

        $this->get(AnnouncementResource::getUrl('view', ['record' => $announcement]))
            ->assertSeeLivewire(ChangesRelationManager::class);
    }

    public function test_a_save_refreshes_the_history_on_the_page(): void
    {
        $announcement = Announcement::factory()->create();

        Livewire::actingAs($this->staff())
            ->test(EditAnnouncement::class, ['record' => $announcement->getKey()])
            ->fillForm(['title' => ['en' => 'Moved']])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertDispatched(ChangesRelationManager::ANNOUNCEMENT_SAVED);
    }

    public function test_the_panel_hides_the_history_until_its_migration_has_run(): void
    {
        Schema::drop('announcement_changes');
        $announcement = Announcement::factory()->create();

        $this->actingAs($this->staff())
            ->get(AnnouncementResource::getUrl('edit', ['record' => $announcement]))
            ->assertOk()
            ->assertDontSeeLivewire(ChangesRelationManager::class);
    }

    public function test_a_host_audience_is_offered_only_while_a_resolver_is_bound(): void
    {
        config()->set('magic-starter.announcements.audiences', ['paid' => 'Paid members']);
        $offered = fn (): array => array_keys($this->audienceSelect()->getOptions());

        $this->assertSame(['everyone', 'guests', 'signed_in'], $offered());

        $this->app->instance(ResolvesAnnouncementAudience::class, new class implements ResolvesAnnouncementAudience
        {
            public function includes(?Authenticatable $user, string $audience): bool
            {
                return true;
            }
        });

        $this->assertSame(['everyone', 'guests', 'signed_in', 'paid'], $offered());
    }

    private function audienceSelect(): Select
    {
        $select = Livewire::actingAs($this->staff())
            ->test(CreateAnnouncement::class)
            ->instance()
            ->getSchema('form')
            ->getComponent('audience');

        $this->assertInstanceOf(Select::class, $select);

        return $select;
    }

    private function staff(): ConcreteAdminUser
    {
        config()->set('magic-starter.admin.emails', ['staff@example.com']);

        return $this->user('staff@example.com');
    }

    private function user(string $email): ConcreteAdminUser
    {
        return ConcreteAdminUser::query()->firstOrCreate(['email' => $email], [
            'name' => strstr($email, '@', true),
            'password' => 'secret',
            'email_verified_at' => Carbon::now(),
        ]);
    }
}
