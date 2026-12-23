<?php

namespace AnilcanCakir\MagicStarter\Tests\Actions;

use AnilcanCakir\MagicStarter\Contracts\CreatesAnnouncements;
use AnilcanCakir\MagicStarter\Contracts\DeletesAnnouncements;
use AnilcanCakir\MagicStarter\Contracts\ResolvesAnnouncementAudience;
use AnilcanCakir\MagicStarter\Contracts\UpdatesAnnouncements;
use AnilcanCakir\MagicStarter\Enums\AnnouncementPlatform;
use AnilcanCakir\MagicStarter\Enums\AnnouncementSeverity;
use AnilcanCakir\MagicStarter\Models\Announcement;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteTeam;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteUser;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use DateTime;
use DateTimeImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The write contracts staff publish announcements through: what they refuse,
 * how the window is stored, and the trace every write leaves.
 */
class AnnouncementActionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'magic-starter.supported_locales' => ['en', 'tr'],
            'magic-starter.defaults.locale' => 'en',
        ]);

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name')->nullable();
            $table->timestamps();
        });

        (require __DIR__ . '/../../database/migrations/create_announcements_table.php')->up();
    }

    public function test_create_stores_the_notice_and_who_wrote_it(): void
    {
        $staff = $this->staff();

        $announcement = $this->create($staff, [
            'title' => ['en' => 'Maintenance', 'tr' => ''],
            'platforms' => ['ios', AnnouncementPlatform::WEB, 'ios'],
        ])->fresh();

        $this->assertSame(['en' => 'Maintenance'], $announcement->title);
        $this->assertSame(['ios', 'web'], $announcement->platforms);
        $this->assertSame(AnnouncementSeverity::INFO, $announcement->severity);
        $this->assertSame($staff->getKey(), $announcement->created_by);
        $this->assertSame($staff->getKey(), $announcement->updated_by);
        $this->assertNotNull($announcement->created_at);
    }

    public function test_an_empty_platform_list_is_stored_as_no_filter(): void
    {
        $this->assertNull($this->create($this->staff(), ['platforms' => []])->fresh()->platforms);
    }

    public function test_the_window_is_stored_in_utc(): void
    {
        $announcement = $this->create($this->staff(), [
            'starts_at' => '2027-01-10T08:00:00+03:00',
            'ends_at' => '2027-01-10T09:00:00+03:00',
        ]);

        $row = DB::table('announcements')->first();

        $this->assertSame('2027-01-10 05:00:00', $row->starts_at);
        $this->assertSame('2027-01-10 06:00:00', $row->ends_at);
        $this->assertSame('2027-01-10T06:00:00Z', $announcement->fresh()->ends_at->toIso8601ZuluString());
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function refusals(): array
    {
        return [
            'no start' => ['starts_at', ['starts_at' => null]],
            'no end' => ['ends_at', ['ends_at' => null]],
            'an end at the start' => ['ends_at', ['ends_at' => '2027-01-10 05:00:00']],
            'an end before the start' => ['ends_at', ['ends_at' => '2027-01-10 04:59:59']],
            'an end before the start across offsets' => ['ends_at', ['ends_at' => '2027-01-10T07:00:00+03:00']],
            'no default locale title' => ['title.en', ['title' => ['tr' => 'Bakim']]],
            'no default locale body' => ['body.en', ['body' => ['tr' => 'Bakim']]],
            'an unsupported locale' => ['title', ['title' => ['en' => 'Maintenance', 'de' => 'Wartung']]],
            'a long title' => ['title.en', ['title' => ['en' => str_repeat('a', 121)]]],
            'a long body' => ['body.tr', ['body' => ['en' => 'Short', 'tr' => str_repeat('a', 1001)]]],
            'an unknown severity' => ['severity', ['severity' => 'fatal']],
            'an unknown audience' => ['audience', ['audience' => 'paid']],
            'an unknown platform' => ['platforms.0', ['platforms' => ['toaster']]],
            'no dismissible flag' => ['dismissible', ['dismissible' => null]],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('refusals')]
    public function test_create_and_update_refuse(string $field, array $overrides): void
    {
        $announcement = $this->create($this->staff());
        $input = $this->input($overrides);

        $this->assertRefused($field, fn () => app(CreatesAnnouncements::class)->create($this->staff(), $input));
        $this->assertRefused(
            $field,
            fn () => app(UpdatesAnnouncements::class)->update($this->staff(), $announcement, $input),
        );
        $this->assertSame(1, Announcement::query()->count());
    }

    public function test_the_longest_texts_are_accepted(): void
    {
        $announcement = $this->create($this->staff(), [
            'title' => ['en' => str_repeat('ç', 120)],
            'body' => ['en' => str_repeat('ç', 1000)],
        ]);

        $this->assertTrue($announcement->exists);
    }

    public function test_a_host_audience_is_accepted_only_while_a_resolver_is_bound(): void
    {
        config(['magic-starter.announcements.audiences' => ['paid' => 'Paid members']]);

        $this->assertRefused('audience', fn () => $this->create($this->staff(), ['audience' => 'paid']));

        $this->app->instance(ResolvesAnnouncementAudience::class, new class implements ResolvesAnnouncementAudience
        {
            public function includes(?Authenticatable $user, string $audience): bool
            {
                return true;
            }
        });

        $this->assertSame('paid', $this->create($this->staff(), ['audience' => 'paid'])->fresh()->audience);
    }

    public function test_update_keeps_the_author_and_records_who_changed_it_and_when(): void
    {
        $this->travelTo(now()->startOfSecond());
        $author = $this->staff();
        $editor = $this->staff();
        $announcement = $this->create($author);

        $this->travel(1)->hours();
        app(UpdatesAnnouncements::class)->update($editor, $announcement, $this->input([
            'title' => ['en' => 'Moved'],
        ]));

        $announcement = $announcement->fresh();
        $this->assertSame(['en' => 'Moved'], $announcement->title);
        $this->assertTrue($author->is($announcement->creator));
        $this->assertTrue($editor->is($announcement->updater));
        $this->assertTrue($announcement->updated_at->equalTo(now()));
        $this->assertTrue($announcement->created_at->equalTo(now()->subHour()));
    }

    public function test_delete_keeps_the_row_and_who_withdrew_it(): void
    {
        $announcement = $this->create($this->staff());
        $withdrawer = $this->staff();

        app(DeletesAnnouncements::class)->delete($withdrawer, $announcement);

        $this->assertSame(0, Announcement::query()->count());

        $trace = Announcement::withTrashed()->sole();
        $this->assertNotNull($trace->deleted_at);
        $this->assertSame($withdrawer->getKey(), $trace->updated_by);
    }

    public function test_a_withdrawn_notice_cannot_be_updated_through_a_stale_copy(): void
    {
        $stale = $this->create($this->staff());
        $withdrawer = $this->staff();
        app(DeletesAnnouncements::class)->delete($withdrawer, $stale->fresh());

        $this->assertRefused('announcement', fn () => app(UpdatesAnnouncements::class)->update(
            $this->staff(),
            $stale,
            $this->input(['title' => ['en' => 'Moved']]),
        ));

        $trace = Announcement::withTrashed()->sole();
        $this->assertSame(['en' => 'Maintenance'], $trace->title);
        $this->assertSame($withdrawer->getKey(), $trace->updated_by);
    }

    public function test_a_second_delete_keeps_when_and_by_whom_it_was_withdrawn(): void
    {
        $this->travelTo(now()->startOfSecond());
        $stale = $this->create($this->staff());
        $withdrawn = $stale->fresh();
        $withdrawer = $this->staff();
        app(DeletesAnnouncements::class)->delete($withdrawer, $withdrawn);
        $moment = now();

        $this->travel(1)->hours();
        app(DeletesAnnouncements::class)->delete($this->staff(), $stale);
        app(DeletesAnnouncements::class)->delete($this->staff(), $withdrawn);

        $trace = Announcement::withTrashed()->sole();
        $this->assertTrue($trace->deleted_at->equalTo($moment));
        $this->assertTrue($trace->updated_at->equalTo($moment));
        $this->assertSame($withdrawer->getKey(), $trace->updated_by);
        $this->assertTrue($stale->trashed());
    }

    /**
     * The stale copy still holds the submitted title, so comparing against it would skip the column.
     */
    public function test_an_update_through_a_stale_copy_stores_everything_submitted(): void
    {
        $stale = $this->create($this->staff());
        app(UpdatesAnnouncements::class)->update($this->staff(), $stale->fresh(), $this->input([
            'title' => ['en' => 'Moved'],
        ]));

        app(UpdatesAnnouncements::class)->update($this->staff(), $stale, $this->input());

        $this->assertSame(['en' => 'Maintenance'], Announcement::query()->sole()->title);
    }

    public function test_the_window_accepts_native_date_objects(): void
    {
        $announcement = $this->create($this->staff(), [
            'starts_at' => new DateTimeImmutable('2027-01-10T08:00:00+03:00'),
            'ends_at' => new DateTime('2027-01-10T09:00:00+03:00'),
        ])->fresh();

        $this->assertSame('2027-01-10T05:00:00Z', $announcement->starts_at->toIso8601ZuluString());
        $this->assertSame('2027-01-10T06:00:00Z', $announcement->ends_at->toIso8601ZuluString());
    }

    public function test_a_create_the_app_stops_is_refused(): void
    {
        Announcement::creating(static fn (): bool => false);

        $this->assertRefused('announcement', fn () => $this->create($this->staff()));

        $this->assertSame(0, Announcement::query()->count());
    }

    public function test_an_update_the_app_stops_is_refused_and_leaves_the_copy_alone(): void
    {
        $announcement = $this->create($this->staff());
        Announcement::updating(static fn (): bool => false);

        $this->assertRefused('announcement', fn () => app(UpdatesAnnouncements::class)->update(
            $this->staff(),
            $announcement,
            $this->input(['title' => ['en' => 'Moved']]),
        ));

        $this->assertSame(['en' => 'Maintenance'], $announcement->title);
        $this->assertSame(['en' => 'Maintenance'], $announcement->fresh()->title);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function withdrawalEvents(): array
    {
        return [
            'recording who withdrew it' => ['updating'],
            'the soft delete' => ['deleting'],
        ];
    }

    #[DataProvider('withdrawalEvents')]
    public function test_a_withdrawal_the_app_stops_is_refused_and_writes_nothing(string $event): void
    {
        $author = $this->staff();
        $announcement = $this->create($author);
        Announcement::{$event}(static fn (): bool => false);

        $this->assertRefused(
            'announcement',
            fn () => app(DeletesAnnouncements::class)->delete($this->staff(), $announcement),
        );

        $this->assertFalse($announcement->trashed());
        $this->assertSame($author->getKey(), Announcement::query()->sole()->updated_by);
    }

    /**
     * The columns point at `users`, so a key of another model must not reach them.
     */
    public function test_an_actor_that_is_not_the_user_model_is_not_recorded(): void
    {
        $announcement = $this->create(new GenericUser(['id' => (new ConcreteTeam)->newUniqueId()]));

        $this->assertNull($announcement->fresh()->created_by);
    }

    private function staff(): ConcreteUser
    {
        return ConcreteUser::query()->create(['name' => 'Staff']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function create(Authenticatable $actor, array $overrides = []): Announcement
    {
        /** @var Announcement $announcement */
        $announcement = app(CreatesAnnouncements::class)->create($actor, $this->input($overrides));

        return $announcement;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return array_replace([
            'title' => ['en' => 'Maintenance'],
            'body' => ['en' => 'Back at six.'],
            'severity' => 'info',
            'audience' => 'everyone',
            'platforms' => null,
            'dismissible' => true,
            'starts_at' => '2027-01-10 05:00:00',
            'ends_at' => '2027-01-10 06:00:00',
        ], $overrides);
    }

    private function assertRefused(string $field, callable $write): void
    {
        try {
            $write();
        } catch (ValidationException $refusal) {
            $this->assertArrayHasKey($field, $refusal->errors());

            return;
        }

        $this->fail('Expected the write to be refused with a ValidationException.');
    }
}
