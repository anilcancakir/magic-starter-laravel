<?php

namespace AnilcanCakir\MagicStarter\Tests\Actions;

use AnilcanCakir\MagicStarter\Contracts\LiftsSuspensions;
use AnilcanCakir\MagicStarter\Contracts\SuspendsUsers;
use AnilcanCakir\MagicStarter\Enums\SuspensionReason;
use AnilcanCakir\MagicStarter\Events\UserSuspended;
use AnilcanCakir\MagicStarter\Events\UserSuspensionLifted;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Support\Suspensions\Suspension;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteUser;
use AnilcanCakir\MagicStarter\Tests\Fixtures\NumberedSuspensionReason;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Suspending and lifting: what lands on the row, who is refused, and what the host is told.
 */
final class SuspendUserTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['magic-starter.features' => [Features::suspensions()]]);
        Carbon::setTestNow('2030-01-10 12:00:00');
        Event::fake([UserSuspended::class, UserSuspensionLifted::class]);
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function keyModes(): array
    {
        return [
            'uuid keys' => [true],
            'integer keys' => [false],
        ];
    }

    #[DataProvider('keyModes')]
    public function test_a_suspension_is_stored_read_and_lifted_in_both_key_modes(bool $uuids): void
    {
        config(['magic-starter.use_uuids' => $uuids]);
        $this->migrate();
        [$staff, $member, $other] = [$this->user('staff'), $this->user('member'), $this->user('other')];

        app(SuspendsUsers::class)->suspend($staff, $member, [
            'reason' => 'abuse',
            'until' => '2030-02-01 00:00:00',
            'note' => 'Second report.',
        ]);

        $row = DB::table('users')->where('id', $member->getKey())->first();
        $this->assertSame('2030-01-10 12:00:00', $row->suspended_at);
        $this->assertSame('2030-02-01 00:00:00', $row->suspended_until);
        $this->assertSame('abuse', $row->suspension_reason);
        $this->assertSame('Second report.', $row->suspension_note);
        $this->assertSame('abuse', Suspension::of($member)?->reason);
        $this->assertNull(Suspension::of($other->refresh()));
        $this->assertSame(
            [$member->getKey()],
            Suspension::whereSuspended(ConcreteUser::query())->pluck('id')->all(),
        );
        $this->assertEqualsCanonicalizing(
            [$staff->getKey(), $other->getKey()],
            Suspension::whereNotSuspended(ConcreteUser::query())->pluck('id')->all(),
        );

        $this->assertTrue(app(LiftsSuspensions::class)->lift($staff, $member));

        $row = DB::table('users')->where('id', $member->getKey())->first();
        $this->assertNull($row->suspended_at);
        $this->assertNull($row->suspended_until);
        $this->assertNull($row->suspension_reason);
        $this->assertNull($row->suspension_note);
        $this->assertNull(Suspension::of($member));
    }

    public function test_both_changes_are_announced_with_who_made_them(): void
    {
        $this->migrate();
        [$staff, $member] = [$this->user('staff'), $this->user('member')];

        app(SuspendsUsers::class)->suspend($staff, $member, ['reason' => SuspensionReason::SPAM]);
        app(LiftsSuspensions::class)->lift($staff, $member);

        Event::assertDispatched(
            UserSuspended::class,
            static fn (UserSuspended $event): bool => $member->is($event->user) && $staff->is($event->actor),
        );
        Event::assertDispatched(
            UserSuspensionLifted::class,
            static fn (UserSuspensionLifted $event): bool => $member->is($event->user) && $staff->is($event->actor),
        );
    }

    public function test_an_end_in_another_time_zone_is_stored_in_the_apps(): void
    {
        $this->migrate();
        $member = $this->user('member');

        app(SuspendsUsers::class)->suspend($this->user('staff'), $member, [
            'reason' => 'spam',
            'until' => '2030-02-01T03:00:00+03:00',
        ]);

        $this->assertSame('2030-02-01 00:00:00', DB::table('users')->where('id', $member->getKey())->value('suspended_until'));
    }

    public function test_a_change_replaces_the_suspension_and_keeps_its_start(): void
    {
        $this->migrate();
        [$staff, $member] = [$this->user('staff'), $this->user('member')];
        app(SuspendsUsers::class)->suspend($staff, $member, [
            'reason' => 'spam',
            'until' => '2030-02-01 00:00:00',
            'note' => 'First.',
        ]);

        Carbon::setTestNow('2030-01-12 12:00:00');
        app(SuspendsUsers::class)->suspend($staff, $member, ['reason' => 'abuse']);

        $row = DB::table('users')->where('id', $member->getKey())->first();
        $this->assertSame('2030-01-10 12:00:00', $row->suspended_at);
        $this->assertNull($row->suspended_until);
        $this->assertSame('abuse', $row->suspension_reason);
        $this->assertNull($row->suspension_note);
    }

    public function test_a_suspension_after_an_ended_one_starts_now(): void
    {
        $this->migrate();
        [$staff, $member] = [$this->user('staff'), $this->user('member')];
        app(SuspendsUsers::class)->suspend($staff, $member, ['reason' => 'spam', 'until' => '2030-01-11 00:00:00']);

        Carbon::setTestNow('2030-03-01 12:00:00');
        $this->assertFalse(app(LiftsSuspensions::class)->lift($staff, $member));
        app(SuspendsUsers::class)->suspend($staff, $member, ['reason' => 'spam']);

        $this->assertSame('2030-03-01 12:00:00', DB::table('users')->where('id', $member->getKey())->value('suspended_at'));
        Event::assertNotDispatched(UserSuspensionLifted::class);
    }

    public function test_a_stale_instance_writes_only_the_suspension(): void
    {
        $this->migrate();
        [$staff, $member] = [$this->user('staff'), $this->user('member')];
        DB::table('users')->where('id', $member->getKey())->update(['name' => 'Renamed']);
        $member->setAttribute('name', 'Unsaved');

        app(SuspendsUsers::class)->suspend($staff, $member, ['reason' => 'spam']);

        $this->assertSame('Renamed', DB::table('users')->where('id', $member->getKey())->value('name'));
        $this->assertSame(['name'], array_keys($member->getDirty()));
    }

    public function test_nobody_suspends_themselves_or_lifts_their_own_suspension(): void
    {
        $this->migrate();
        [$staff, $member] = [$this->user('staff'), $this->user('member')];
        app(SuspendsUsers::class)->suspend($staff, $member, ['reason' => 'spam']);

        $this->assertRefused('user', static fn () => app(SuspendsUsers::class)->suspend($staff, $staff, ['reason' => 'spam']));
        $this->assertRefused('user', static fn () => app(LiftsSuspensions::class)->lift($member, $member));

        $this->assertNull(Suspension::of($staff->refresh()));
        $this->assertNotNull(Suspension::of($member->refresh()));
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function refusedInput(): array
    {
        return [
            'no reason' => ['reason', []],
            'an unknown reason' => ['reason', ['reason' => 'weather']],
            'a reason that is a list' => ['reason', ['reason' => ['spam']]],
            'an end in the past' => ['until', ['reason' => 'spam', 'until' => '2030-01-10 11:59:59']],
            'an end that is no date' => ['until', ['reason' => 'spam', 'until' => 'soon']],
            'an end no column holds' => ['until', ['reason' => 'spam', 'until' => '99999-01-01']],
            'a note that is too long' => ['note', ['reason' => 'spam', 'note' => str_repeat('a', 2001)]],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    #[DataProvider('refusedInput')]
    public function test_bad_input_suspends_nobody(string $field, array $input): void
    {
        $this->migrate();
        [$staff, $member] = [$this->user('staff'), $this->user('member')];

        $this->assertRefused($field, static fn () => app(SuspendsUsers::class)->suspend($staff, $member, $input));

        $this->assertNull(DB::table('users')->where('id', $member->getKey())->value('suspended_at'));
        Event::assertNotDispatched(UserSuspended::class);
    }

    public function test_the_app_brings_its_own_reasons_integer_values_included(): void
    {
        config(['magic-starter.suspensions.reasons' => NumberedSuspensionReason::class]);
        $this->migrate();
        [$staff, $member] = [$this->user('staff'), $this->user('member')];

        app(SuspendsUsers::class)->suspend($staff, $member, ['reason' => '7']);

        $suspension = Suspension::of($member->refresh());
        $this->assertSame('7', $suspension?->reason);
        $this->assertSame('You broke the rules of the kitchen.', $suspension->message());
        $this->assertRefused('reason', static fn () => app(SuspendsUsers::class)->suspend($staff, $member, ['reason' => 'spam']));
    }

    public function test_the_migration_keeps_columns_the_app_already_has(): void
    {
        $this->migrate();
        $member = $this->user('member');
        app(SuspendsUsers::class)->suspend($this->user('staff'), $member, ['reason' => 'spam']);
        $migration = require __DIR__ . '/../../database/migrations/add_suspension_columns_to_users_table.php';

        $migration->up();
        $migration->down();

        $this->assertTrue(Schema::hasColumns('users', Suspension::COLUMNS));
        $this->assertNotNull(Suspension::of($member->refresh()));
    }

    private function migrate(): void
    {
        foreach (['create_users_table.php', 'add_suspension_columns_to_users_table.php'] as $file) {
            (require __DIR__ . '/../../database/migrations/' . $file)->up();
        }
    }

    private function user(string $name): ConcreteUser
    {
        return ConcreteUser::query()->create([
            'name' => $name,
            'email' => "{$name}@example.test",
            'password' => 'secret',
        ]);
    }

    private function assertRefused(string $field, callable $call): void
    {
        try {
            $call();
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());

            return;
        }

        $this->fail("Nothing refused [{$field}].");
    }
}
