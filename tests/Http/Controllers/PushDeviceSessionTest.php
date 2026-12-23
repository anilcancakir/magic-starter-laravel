<?php

namespace AnilcanCakir\MagicStarter\Tests\Http\Controllers;

use AnilcanCakir\MagicStarter\Contracts\RevokesApiTokens;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Models\PersonalAccessToken;
use AnilcanCakir\MagicStarter\Models\PushDevice;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use AnilcanCakir\MagicStarter\Traits\HasNotifications;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\SanctumServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A device's push registration ends with the session that reported it.
 */
final class PushDeviceSessionTest extends TestCase
{
    private const PASSWORD = 'Password-123';

    private PushDeviceSessionUser $user;

    /**
     * @param  \Illuminate\Foundation\Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            SanctumServiceProvider::class,
            MagicStarterServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $app['config']->set('auth.providers.users.model', PushDeviceSessionUser::class);
        $app['config']->set('magic-starter.models.user', PushDeviceSessionUser::class);
        $app['config']->set('magic-starter.features', [
            Features::notifications(),
            Features::onesignal(),
            Features::sessions(),
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::useUserModel(PushDeviceSessionUser::class);

        // Testbench turns SQLite's foreign keys off; an application has them on.
        Schema::enableForeignKeyConstraints();

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });

        $this->migrate('create_personal_access_tokens_table');
        $this->migrate('add_device_info_to_personal_access_tokens_table');
        $this->migrate('create_push_devices_table');
        $this->migrate('add_personal_access_token_id_to_push_devices_table');

        $this->user = PushDeviceSessionUser::query()->create([
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'password' => Hash::make(self::PASSWORD),
        ]);
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();

        parent::tearDown();
    }

    public function test_a_report_is_tied_to_the_token_it_came_with(): void
    {
        $token = $this->user->createToken('phone');

        $this->report($token, $id = (string) Str::uuid())->assertNoContent();

        $device = PushDevice::query()->sole();
        $this->assertSame($id, $device->subscription_id);
        $this->assertSame($token->accessToken->getKey(), $device->personal_access_token_id);
    }

    public function test_a_later_sign_in_on_the_same_device_takes_the_row_over(): void
    {
        $id = (string) Str::uuid();
        $first = $this->user->createToken('phone');
        $second = $this->user->createToken('phone');
        $this->report($first, $id)->assertNoContent();
        $this->report($second, $id)->assertNoContent();

        $first->accessToken->delete();

        $this->assertSame($second->accessToken->getKey(), PushDevice::query()->sole()->personal_access_token_id);
    }

    public function test_ending_one_session_removes_that_device_only(): void
    {
        [$phone, $laptop, $laptopId] = $this->twoDevices();

        $this->callAs($laptop, 'DELETE', '/sessions/' . $phone->accessToken->getKey());

        $this->assertSame([$laptopId], PushDevice::query()->pluck('subscription_id')->all());
    }

    public function test_ending_the_other_sessions_keeps_the_current_device(): void
    {
        [, $laptop, $laptopId] = $this->twoDevices();

        $this->callAs($laptop, 'DELETE', '/sessions/other');

        $this->assertSame([$laptopId], PushDevice::query()->pluck('subscription_id')->all());
    }

    public function test_signing_out_removes_the_device_without_a_release(): void
    {
        [$phone, , $laptopId] = $this->twoDevices();

        $this->callAs($phone, 'POST', '/auth/logout');

        $this->assertSame([$laptopId], PushDevice::query()->pluck('subscription_id')->all());
    }

    public function test_revoking_one_token_removes_its_device(): void
    {
        [$phone, , $laptopId] = $this->twoDevices();

        app(RevokesApiTokens::class)->revoke($this->user, (string) $phone->accessToken->getKey());

        $this->assertSame([$laptopId], PushDevice::query()->pluck('subscription_id')->all());
    }

    public function test_a_row_from_before_the_tie_stays_until_its_device_reports_again(): void
    {
        $id = (string) Str::uuid();
        $phone = $this->user->createToken('phone');
        $laptop = $this->user->createToken('laptop');
        PushDevice::query()->create([
            'user_id' => $this->user->getKey(),
            'external_id' => 'user_' . $this->user->getKey(),
            'subscription_id' => $id,
            'reachability' => PushDevice::REACHABLE,
            'captured_at' => now(),
            'reported_at' => now(),
        ]);

        $this->callAs($laptop, 'DELETE', '/sessions/other');
        $this->assertSame([$id], PushDevice::subscriptionIdsFor($this->user));

        $this->report($laptop, $id)->assertNoContent();
        $laptop->accessToken->delete();
        $this->assertSame([], PushDevice::subscriptionIdsFor($this->user));
        $this->assertModelMissing($phone->accessToken);
    }

    /**
     * A token that is refused keeps its row until it is pruned, so the row alone says nothing.
     *
     * @return array<string, array{array<string, mixed>, array<string, int>, bool}>
     */
    public static function tokenLives(): array
    {
        $limits = [
            'sanctum.expiration' => 60,
            'magic-starter.token_idle_minutes' => 30,
        ];

        return [
            'no limit' => [['created_at' => 9000, 'last_used_at' => 9000], [], true],
            'inside every limit' => [['created_at' => 59, 'last_used_at' => 29, 'expires_at' => -1], $limits, true],
            'past its own expiry' => [['expires_at' => 1], [], false],
            'older than sanctum.expiration' => [['created_at' => 61, 'last_used_at' => 1], $limits, false],
            'unused for longer than the idle limit' => [['created_at' => 59, 'last_used_at' => 31], $limits, false],
        ];
    }

    /**
     * @param  array<string, int>  $minutesAgo  what to set on the token, in minutes before now
     * @param  array<string, int>  $limits
     */
    #[DataProvider('tokenLives')]
    public function test_a_device_counts_only_while_its_token_signs_in(array $minutesAgo, array $limits, bool $live): void
    {
        $this->freezeSecond();
        $token = $this->user->createToken('phone');
        $this->report($token, $id = (string) Str::uuid())->assertNoContent();
        config($limits);
        $token->accessToken->refresh()->forceFill(array_map(
            static fn (int $minutes): Carbon => now()->subMinutes($minutes),
            $minutesAgo,
        ))->save();

        $this->assertSame($live ? [$id] : [], PushDevice::subscriptionIdsFor($this->user));
        $this->assertSame($live, PushDevice::canReachByPush($this->user));
        $this->as($token)->getJson('/sessions')->assertStatus($live ? 200 : 401);
    }

    public function test_a_tied_device_has_no_age_limit_of_its_own(): void
    {
        $token = $this->user->createToken('phone');
        $this->report($token, $id = (string) Str::uuid())->assertNoContent();
        PushDevice::query()->update(['reported_at' => now()->subDays(90)]);

        $this->assertSame([$id], PushDevice::subscriptionIdsFor($this->user));
    }

    /**
     * The guard has let the request in when the session ends, so the report must not bring the device back.
     */
    public function test_a_report_whose_session_ended_meanwhile_is_refused(): void
    {
        $token = $this->user->createToken('phone');
        Event::listen(TokenAuthenticated::class, static function (TokenAuthenticated $event): void {
            PersonalAccessToken::query()->whereKey($event->token->getKey())->delete();
        });

        $this->report($token, (string) Str::uuid())->assertUnauthorized();

        $this->assertSame(0, PushDevice::query()->count());
    }

    /**
     * A session that ends while the report runs has to wait for the row, or the row would outlive it.
     *
     * The second connection ends the session once the report reaches `push_devices`, and gives up on a lock
     * timeout. Without the shared lock on the token its delete goes through before the row is written.
     */
    public function test_a_session_cannot_end_between_the_check_and_the_row(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Row locks show only on PostgreSQL; run with DB_CONNECTION=pgsql.');
        }

        $token = $this->user->createToken('phone');
        config()->set('database.connections.session_ender', config('database.connections.pgsql'));
        $ender = DB::connection('session_ender');
        $ender->statement("set lock_timeout = '300ms'");
        $endSession = static fn (): int => $ender->table('personal_access_tokens')
            ->where('id', $token->accessToken->getKey())
            ->delete();
        $refusal = null;
        DB::connection()->listen(static function (QueryExecuted $query) use ($endSession, &$refusal): void {
            if ($refusal !== null
                || $query->connectionName !== 'pgsql'
                || ! str_contains($query->sql, 'from "push_devices"')
            ) {
                return;
            }

            try {
                $endSession();
                $refusal = 'the session ended';
            } catch (QueryException $exception) {
                $refusal = $exception->getCode();
            }
        });

        try {
            $this->report($token, (string) Str::uuid())->assertNoContent();

            // 55P03: lock_not_available, the lock timeout and nothing else.
            $this->assertSame('55P03', $refusal);
            $this->assertSame(1, PushDevice::query()->count());

            // Released, the session ends and takes the row with it.
            $this->assertSame(1, $endSession());
            $this->assertSame(0, PushDevice::query()->count());
        } finally {
            $ender->disconnect();
        }
    }

    /**
     * An application that has not run the new migration yet keeps its registrations.
     */
    public function test_a_report_is_stored_without_the_column(): void
    {
        (require __DIR__ . '/../../../database/migrations/add_personal_access_token_id_to_push_devices_table.php')->down();

        $this->report($this->user->createToken('phone'), $id = (string) Str::uuid())->assertNoContent();

        $this->assertSame([$id], PushDevice::subscriptionIdsFor($this->user));
    }

    /**
     * @return array{NewAccessToken, NewAccessToken, string} the phone, the laptop and the laptop's subscription id
     */
    private function twoDevices(): array
    {
        $phone = $this->user->createToken('phone');
        $laptop = $this->user->createToken('laptop');
        $this->report($phone, (string) Str::uuid())->assertNoContent();
        $this->report($laptop, $laptopId = (string) Str::uuid())->assertNoContent();
        $this->assertSame(2, PushDevice::query()->count());

        return [
            $phone,
            $laptop,
            $laptopId,
        ];
    }

    private function report(NewAccessToken $token, string $subscriptionId): TestResponse
    {
        return $this->as($token)->postJson('/devices/push-state', [
            'external_id' => 'user_' . $this->user->getKey(),
            'subscription_id' => $subscriptionId,
            'reachability' => PushDevice::REACHABLE,
            'captured_at' => now()->toIso8601String(),
        ]);
    }

    private function callAs(NewAccessToken $token, string $method, string $uri): void
    {
        $this->as($token)->json($method, $uri, ['password' => self::PASSWORD])->assertSuccessful();
    }

    /**
     * Act with the token, without the user an earlier request of the test left in the guard.
     */
    private function as(NewAccessToken $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token->plainTextToken);
    }

    private function migrate(string $migration): void
    {
        (require __DIR__ . "/../../../database/migrations/{$migration}.php")->up();
    }
}

final class PushDeviceSessionUser extends Authenticatable
{
    use HasApiTokens;
    use HasNotifications;
    use HasUuids;

    protected $table = 'users';

    protected $guarded = [];
}
