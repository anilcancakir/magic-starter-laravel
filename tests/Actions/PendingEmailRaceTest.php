<?php

namespace AnilcanCakir\MagicStarter\Tests\Actions;

use AnilcanCakir\MagicStarter\Contracts\ConfirmsPendingEmails;
use AnilcanCakir\MagicStarter\Contracts\UpdatesUserProfiles;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Notifications\PendingEmailNotification;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use AnilcanCakir\MagicStarter\Support\PendingEmail;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Two requests on one account: each works with the user it loaded, and the locked row decides.
 */
final class PendingEmailRaceTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $app['config']->set('auth.providers.users.model', PendingEmailRaceTestUser::class);
        $app['config']->set('magic-starter.models.user', PendingEmailRaceTestUser::class);
        $app['config']->set('magic-starter.features', [
            Features::pendingEmail(),
            Features::emailOtp(),
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::useUserModel(PendingEmailRaceTestUser::class);
        Notification::fake();

        foreach ([
            'create_users_table',
            'add_guest_and_phone_fields_to_users_table',
            'add_localization_fields_to_users_table',
            'add_pending_email_to_users_table',
        ] as $migration) {
            (require __DIR__ . "/../../database/migrations/{$migration}.php")->up();
        }
    }

    protected function tearDown(): void
    {
        PendingEmailRaceTestUser::flushEventListeners();
        MagicStarter::reset();

        parent::tearDown();
    }

    public function test_a_stale_form_does_not_write_the_old_address_back_over_a_swap(): void
    {
        $user = $this->makeUser();
        $stale = $user->fresh();
        $this->update($user, ['email' => 'new@example.com']);
        $this->assertTrue($this->confirm($user, $this->code()));

        $this->update($stale, ['name' => 'Renamed', 'email' => 'old@example.com']);

        $stored = $user->fresh();
        $this->assertSame(['Renamed', 'new@example.com'], [$stored->name, $stored->email]);
        $this->assertNotNull($stored->email_verified_at);
        $this->assertSame('new@example.com', $stale->email);
    }

    public function test_a_change_to_the_address_the_account_moved_to_meanwhile_starts_nothing(): void
    {
        $user = $this->makeUser();
        $stale = $user->fresh();
        $this->update($user, ['email' => 'new@example.com']);
        $this->confirm($user, $this->code());

        $this->update($stale, ['email' => 'new@example.com']);

        $this->assertNull($user->fresh()->pending_email);
        Notification::assertSentOnDemandTimes(PendingEmailNotification::class, 1);
    }

    public function test_an_empty_address_that_was_empty_already_leaves_a_swapped_one(): void
    {
        $user = $this->makeUser(null);
        $stale = $user->fresh();
        $this->update($user, ['email' => 'new@example.com']);
        $this->confirm($user, $this->code());

        $this->update($stale, ['email' => null, 'name' => 'Renamed']);

        $this->assertSame('new@example.com', $user->fresh()->email);
    }

    public function test_a_change_on_an_account_that_was_reset_since_is_refused(): void
    {
        $user = $this->makeUser();
        DB::table('users')->update(['remember_token' => 'rotated']);

        try {
            $this->update($user, ['email' => 'new@example.com', 'name' => 'Renamed']);
            $this->fail('The change was saved on an account that was reset.');
        } catch (AuthenticationException) {
            $stored = $user->fresh();
            $this->assertSame(['User', null], [$stored->name, $stored->pending_email]);
            Notification::assertNothingSent();
        }
    }

    public function test_a_code_is_judged_against_the_change_that_replaced_its_own(): void
    {
        $user = $this->makeUser();
        $this->update($user, ['email' => 'new@example.com']);
        $stale = $user->fresh();
        $this->update($user, ['email' => 'other@example.com']);

        // The two codes are equal once in a million runs; the address still tells them apart.
        $this->assertFalse($this->confirm($stale, $this->code()));
        $this->assertSame('old@example.com', $user->fresh()->email);
        $this->assertTrue($this->confirm($stale, $this->code('other@example.com')));
        $this->assertSame('other@example.com', $user->fresh()->email);
    }

    public function test_a_save_the_app_stops_starts_nothing_and_mails_nothing(): void
    {
        $user = $this->makeUser();
        PendingEmailRaceTestUser::updating(fn (): bool => false);

        $this->update($user, ['email' => 'new@example.com']);

        $this->assertNull($user->fresh()->pending_email);
        Notification::assertNothingSent();
    }

    /**
     * An override may fill the user with the input before it calls the package's action.
     */
    public function test_an_address_an_override_already_put_on_the_user_still_has_to_be_proven(): void
    {
        $user = $this->makeUser();
        $input = ['name' => 'Renamed', 'email' => 'new@example.com'];

        $this->update($user->fill($input), $input);

        $stored = $user->fresh();
        $this->assertSame(
            ['Renamed', 'old@example.com', 'new@example.com'],
            [$stored->name, $stored->email, $stored->pending_email],
        );
    }

    public function test_clear_empties_the_change_without_saving_and_only_with_the_feature(): void
    {
        $user = $this->makeUser();
        $this->update($user, ['email' => 'new@example.com']);
        $user = $user->fresh();

        config(['magic-starter.features' => []]);
        PendingEmail::clear($user);
        $this->assertFalse($user->isDirty());

        config(['magic-starter.features' => [Features::pendingEmail()]]);
        PendingEmail::clear($user);
        $this->assertNotNull($user->fresh()->pending_email);

        $user->save();
        $stored = DB::table('users')->sole();
        $this->assertNull($stored->pending_email);
        $this->assertNull($stored->pending_email_secret);
        $this->assertNull($stored->pending_email_expires_at);
        $this->assertSame(0, (int) $stored->pending_email_guesses);
    }

    /**
     * A confirm that arrives while another transaction holds the row waits for it: it gives up on a lock timeout
     * here, which proves that it neither counted a guess nor swapped on what it could read without the lock.
     */
    public function test_a_confirm_waits_for_whoever_holds_the_row(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Row locks show only on PostgreSQL; run with DB_CONNECTION=pgsql.');
        }

        $user = $this->makeUser();
        $this->update($user, ['email' => 'new@example.com']);

        config()->set('database.connections.pending_email_holder', config('database.connections.pgsql'));
        $holder = DB::connection('pending_email_holder');
        $holder->beginTransaction();
        $holder->select('select id from users where id = ? for update', [$user->getKey()]);

        DB::statement("set lock_timeout = '300ms'");
        $writes = 0;
        DB::listen(function (QueryExecuted $query) use (&$writes): void {
            if ($query->connectionName !== 'pending_email_holder' && str_starts_with($query->sql, 'update')) {
                $writes++;
            }
        });

        try {
            $this->confirm($user, $this->code());
            $this->fail('The confirm read a row another transaction holds.');
        } catch (QueryException $exception) {
            // 55P03: lock_not_available, the lock timeout and nothing else.
            $this->assertSame('55P03', $exception->getCode());
        }

        // The holder replaces the change, so the code that waited is dead once the row is free.
        $holder->table('users')->where('id', $user->getKey())->update(['pending_email' => 'other@example.com']);
        $holder->commit();
        $holder->disconnect();

        $this->assertSame(0, $writes);
        $this->assertFalse($this->confirm($user, $this->code()));
        $this->assertSame('old@example.com', $user->fresh()->email);
    }

    private function makeUser(?string $email = 'old@example.com'): PendingEmailRaceTestUser
    {
        return PendingEmailRaceTestUser::query()->forceCreate([
            'name' => 'User',
            'email' => $email,
            'email_verified_at' => $email === null ? null : now(),
            'password' => 'Password-123',
        ])->fresh();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function update(PendingEmailRaceTestUser $user, array $input): void
    {
        app(UpdatesUserProfiles::class)->update($user, $input);
    }

    private function confirm(PendingEmailRaceTestUser $user, string $code): bool
    {
        return app(ConfirmsPendingEmails::class)->confirmCode($user, $code);
    }

    private function code(string $address = 'new@example.com'): string
    {
        return Notification::sent(
            new AnonymousNotifiable,
            PendingEmailNotification::class,
            fn ($mail, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === $address,
        )->last()->code;
    }
}

/**
 * @property string $name
 * @property string|null $email
 * @property string|null $pending_email
 * @property string|null $email_verified_at
 */
final class PendingEmailRaceTestUser extends Authenticatable
{
    use ConditionallyUsesUuids;

    protected $table = 'users';

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'phone',
        'phone_country',
        'locale',
        'timezone',
    ];
}
