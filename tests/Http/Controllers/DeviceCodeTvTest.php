<?php

namespace AnilcanCakir\MagicStarter\Tests\Http\Controllers;

use AnilcanCakir\MagicStarter\Enums\DeviceCodeStatus;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Models\DeviceCode;
use AnilcanCakir\MagicStarter\Models\PersonalAccessToken;
use AnilcanCakir\MagicStarter\Notifications\DeviceSignedInNotification;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use AnilcanCakir\MagicStarter\Support\DeviceUserCodes;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\Sanctum;
use Laravel\Sanctum\SanctumServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * Drives the device's half of the device-code sign-in over HTTP: ask for a code, then poll until a signed-in session
 * has decided it. Approved rows are seeded straight into the table, since the approval is another step's endpoint.
 *
 * Every refusal asserts that no token exists, because a refused poll that still signs a device in is the failure
 * this suite exists to catch. The row-lock race runs only on PostgreSQL, where `for update` is real.
 */
class DeviceCodeTvTest extends TestCase
{
    private const VERIFICATION_URI = 'https://example.test/tv';

    private const TV_AGENT = 'Watchools (Flutter; tvOS)';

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

    /**
     * The routes are gated on the feature when the provider boots, so it is set before it does.
     *
     * @param  \Illuminate\Foundation\Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('magic-starter.features', [
            Features::deviceCode(),
        ]);
        $app['config']->set('magic-starter.device_code.verification_uri', self::VERIFICATION_URI);
        $app['config']->set('magic-starter.device_code.token_abilities', [
            'app',
        ]);
        $app['config']->set('magic-starter.device_code.token_lifetime_minutes', 129600);
        $app['config']->set('auth.providers.users.model', DeviceCodeTvTestUser::class);
        $app['config']->set('magic-starter.models.user', DeviceCodeTvTestUser::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::useUserModel(DeviceCodeTvTestUser::class);

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->timestamp('deletion_scheduled_at')->nullable();
            $table->timestamp('orphaned_at')->nullable();
            $table->timestamps();
        });

        (require __DIR__ . '/../../../database/migrations/create_personal_access_tokens_table.php')->up();
        (require __DIR__ . '/../../../database/migrations/create_device_codes_table.php')->up();

        Notification::fake();

        // Second precision, the precision the timestamp columns store.
        $this->freezeSecond();
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();

        parent::tearDown();
    }

    public function test_issuing_answers_the_codes_and_stores_only_the_hash(): void
    {
        $response = $this->postJson('/auth/device/code', [
            'device_name' => 'Living room',
        ], [
            'User-Agent' => self::TV_AGENT,
            'CF-IPCountry' => 'tr',
        ]);

        $response->assertOk();
        $this->assertNoStore($response);

        $deviceCode = (string) $response->json('device_code');
        $userCode = (string) $response->json('user_code');

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $deviceCode);
        $this->assertMatchesRegularExpression('/^[' . DeviceUserCodes::ALPHABET . ']{4}-[' . DeviceUserCodes::ALPHABET . ']{4}$/', $userCode);
        $response->assertExactJson([
            'device_code' => $deviceCode,
            'user_code' => $userCode,
            'verification_uri' => self::VERIFICATION_URI,
            'verification_uri_complete' => self::VERIFICATION_URI . '?code=' . $userCode,
            'expires_in' => 600,
            'interval' => 5,
        ]);

        $row = DeviceCode::query()->sole();

        $this->assertSame(hash('sha256', $deviceCode), $row->device_code_hash);
        $this->assertSame(DeviceUserCodes::normalise($userCode), $row->user_code);
        $this->assertSame(DeviceCodeStatus::PENDING, $row->status);
        $this->assertSame(5, $row->interval);
        $this->assertSame('127.0.0.1', $row->issue_ip);
        $this->assertSame(self::TV_AGENT, $row->issue_user_agent);
        $this->assertSame('TR', $row->issue_country);
        $this->assertSame('Living room', $row->reported_name);
        $this->assertTrue($row->expires_at->equalTo(now()->addSeconds(600)));
        $this->assertNull($row->user_id);
        $this->assertNull($row->last_polled_at);
    }

    public function test_the_complete_uri_appends_the_code_to_an_existing_query(): void
    {
        config()->set('magic-starter.device_code.verification_uri', self::VERIFICATION_URI . '?source=tv');

        $response = $this->postJson('/auth/device/code')->assertOk();

        $this->assertSame(
            self::VERIFICATION_URI . '?source=tv&code=' . $response->json('user_code'),
            $response->json('verification_uri_complete'),
        );
    }

    public function test_a_host_gives_the_complete_uri_a_shape_of_its_own(): void
    {
        config()->set('magic-starter.device_code.verification_uri_complete', 'https://app.example.test/s#{code}');
        config()->set('magic-starter.device_code.user_code', [
            'alphabet' => '23456789abcdefghjkmnpqrstuvwxyz',
            'length' => 6,
            'group' => 0,
        ]);

        $response = $this->postJson('/auth/device/code')->assertOk();
        $userCode = (string) $response->json('user_code');

        $this->assertMatchesRegularExpression('/^[2-9a-hjkmnp-z]{6}$/', $userCode);
        $this->assertSame($userCode, DeviceCode::query()->sole()->user_code);
        $response->assertJsonPath('verification_uri', self::VERIFICATION_URI);
        $response->assertJsonPath('verification_uri_complete', 'https://app.example.test/s#' . $userCode);
    }

    public function test_a_verification_uri_of_the_hosts_own_is_never_rewritten(): void
    {
        config()->set('magic-starter.device_code.verification_uri', 'https://example.test/{code}/tv');

        $response = $this->postJson('/auth/device/code')->assertOk();

        $response->assertJsonPath(
            'verification_uri_complete',
            'https://example.test/{code}/tv?code=' . $response->json('user_code'),
        );
    }

    public function test_the_code_goes_into_the_query_in_front_of_a_fragment(): void
    {
        config()->set('magic-starter.device_code.verification_uri', 'https://example.test/tv?a=1#top');

        $response = $this->postJson('/auth/device/code')->assertOk();

        $response->assertJsonPath(
            'verification_uri_complete',
            'https://example.test/tv?a=1&code=' . $response->json('user_code') . '#top',
        );
    }

    public function test_an_unusable_shape_stores_no_code(): void
    {
        config()->set('magic-starter.device_code.user_code', ['group' => -1]);

        $this->withoutExceptionHandling();

        try {
            $this->postJson('/auth/device/code');
            $this->fail('A device code was issued that cannot be shown.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('user_code.group', $exception->getMessage());
        }

        $this->assertSame(0, DeviceCode::query()->count());
    }

    public function test_issuing_fails_loudly_when_the_complete_uri_has_no_place_for_the_code(): void
    {
        config()->set('magic-starter.device_code.verification_uri_complete', 'https://app.example.test/s');

        $this->withoutExceptionHandling();

        try {
            $this->postJson('/auth/device/code');
            $this->fail('A device code was issued with a QR address that does not carry it.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('verification_uri_complete', $exception->getMessage());
        }

        $this->assertSame(0, DeviceCode::query()->count());
    }

    /**
     * A published block holding only the uri replaces the whole shipped block (the merge is one level deep).
     */
    public function test_a_partial_published_block_issues_with_the_shipped_defaults(): void
    {
        config()->set('magic-starter.device_code', [
            'verification_uri' => self::VERIFICATION_URI,
        ]);

        $this->postJson('/auth/device/code')
            ->assertOk()
            ->assertJsonPath('expires_in', 600)
            ->assertJsonPath('interval', 5);

        $row = DeviceCode::query()->sole();

        $this->assertSame(5, $row->interval);
        $this->assertTrue($row->expires_at->equalTo(now()->addSeconds(600)));
    }

    public function test_issuing_without_a_name_or_a_country_stores_nulls(): void
    {
        $this->postJson('/auth/device/code', [], [
            // Cloudflare's word for an unknown country.
            'CF-IPCountry' => 'XX',
        ])->assertOk();

        $row = DeviceCode::query()->sole();

        $this->assertNull($row->reported_name);
        $this->assertNull($row->issue_country);
    }

    public function test_issuing_refuses_a_name_longer_than_sixty_characters(): void
    {
        $response = $this->postJson('/auth/device/code', [
            'device_name' => str_repeat('a', 61),
        ]);

        $response->assertStatus(400)->assertExactJson([
            'error' => 'invalid_request',
        ]);
        $this->assertNoStore($response);
        $this->assertSame(0, DeviceCode::query()->count());
    }

    public function test_issuing_fails_loudly_without_a_verification_uri(): void
    {
        config()->set('magic-starter.device_code.verification_uri', null);

        $this->withoutExceptionHandling();

        try {
            $this->postJson('/auth/device/code');
            $this->fail('A device code was issued with no verification uri to show.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('verification_uri', $exception->getMessage());
        }

        $this->assertSame(0, DeviceCode::query()->count());
    }

    public function test_issuing_is_limited_per_address(): void
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->postJson('/auth/device/code')->assertOk();
        }

        $response = $this->postJson('/auth/device/code');

        $response->assertTooManyRequests();
        $this->assertNoStore($response);
        $this->assertSame(10, DeviceCode::query()->count());
    }

    public function test_a_pending_code_answers_authorization_pending_and_records_the_poll(): void
    {
        $deviceCode = $this->seedRow();

        $response = $this->poll($deviceCode);

        $this->assertRefused($response, 'authorization_pending');
        $this->assertTrue(DeviceCode::query()->sole()->last_polled_at->equalTo(now()));
    }

    public function test_a_poll_inside_the_interval_slows_down_and_grows_the_interval(): void
    {
        $deviceCode = $this->seedRow();

        $this->assertRefused($this->poll($deviceCode), 'authorization_pending');

        $this->travel(2)->seconds();
        $this->assertRefused($this->poll($deviceCode), 'slow_down');
        $this->assertSame(10, DeviceCode::query()->sole()->interval);

        // The early poll is the new reference point, and the grown interval is the one judged.
        $this->travel(8)->seconds();
        $this->assertRefused($this->poll($deviceCode), 'slow_down');
        $this->assertSame(15, DeviceCode::query()->sole()->interval);

        $this->travel(15)->seconds();
        $this->assertRefused($this->poll($deviceCode), 'authorization_pending');
        $this->assertSame(15, DeviceCode::query()->sole()->interval);
    }

    /**
     * The stored poll time has second precision, so a device keeping the interval exactly can read one second short.
     */
    public function test_a_poll_one_second_short_of_the_interval_is_not_early(): void
    {
        $deviceCode = $this->seedRow();

        $this->assertRefused($this->poll($deviceCode), 'authorization_pending');

        $this->travel(4)->seconds();
        $this->assertRefused($this->poll($deviceCode), 'authorization_pending');
        $this->assertSame(5, DeviceCode::query()->sole()->interval);

        $this->travel(3)->seconds();
        $this->assertRefused($this->poll($deviceCode), 'slow_down');
        $this->assertSame(10, DeviceCode::query()->sole()->interval);
    }

    public function test_the_slow_down_step_comes_from_config(): void
    {
        config()->set('magic-starter.device_code.slow_down_step', 7);
        $deviceCode = $this->seedRow();

        $this->poll($deviceCode);
        $this->assertRefused($this->poll($deviceCode), 'slow_down');

        $this->assertSame(12, DeviceCode::query()->sole()->interval);
    }

    public function test_a_denied_code_answers_access_denied(): void
    {
        $deviceCode = $this->seedRow(status: DeviceCodeStatus::DENIED, user: $this->makeUser());

        $this->assertRefused($this->poll($deviceCode), 'access_denied');
    }

    public function test_unknown_expired_and_missing_codes_answer_the_same_bytes(): void
    {
        $user = $this->makeUser();
        $expiredPending = $this->seedRow(deviceCode: 'expired-pending', expiresAt: now()->subSecond());
        $expiredApproved = $this->seedRow(
            deviceCode: 'expired-approved',
            status: DeviceCodeStatus::APPROVED,
            user: $user,
            expiresAt: now()->subSecond(),
        );

        $unknown = $this->poll('never-issued');
        $this->assertRefused($unknown, 'expired_token');

        foreach ([
            $this->poll($expiredPending),
            $this->poll($expiredApproved),
            $this->postJson('/auth/device/token'),
            $this->postJson('/auth/device/token', [
                'device_code' => [
                    'not' => 'a string',
                ],
            ]),
        ] as $response) {
            $this->assertRefused($response, 'expired_token');
            $this->assertSame($unknown->getContent(), $response->getContent());
        }
    }

    public function test_an_approved_code_mints_one_token_for_the_approving_user(): void
    {
        $user = $this->makeUser();
        $deviceCode = $this->seedRow(status: DeviceCodeStatus::APPROVED, user: $user);

        $response = $this->poll($deviceCode, agent: 'Watchools/1.0 poll', ip: '198.51.100.4');

        $response->assertOk()
            ->assertJsonPath('data.user.id', $user->getKey())
            ->assertJsonStructure([
                'data' => [
                    'token',
                    'user',
                ],
            ]);
        $this->assertNoStore($response);

        $token = Sanctum::personalAccessTokenModel()::findToken((string) $response->json('data.token'));

        $this->assertInstanceOf(PersonalAccessToken::class, $token);
        $this->assertTrue($token->tokenable->is($user));
        $this->assertSame('Watchools (tvOS)', $token->name);
        $this->assertSame([
            'app',
            MagicStarter::OPENED_SESSION_ABILITY,
        ], $token->abilities);
        $this->assertTrue($token->expires_at->equalTo(now()->addMinutes(129600)));
        $this->assertSame('198.51.100.4', $token->ip_address);
        $this->assertSame('Watchools/1.0 poll', $token->user_agent);

        $row = DeviceCode::query()->sole();

        $this->assertSame(DeviceCodeStatus::CONSUMED, $row->status);
        $this->assertTrue($row->consumed_at->equalTo(now()));

        Notification::assertSentTo(
            $user,
            DeviceSignedInNotification::class,
            fn (DeviceSignedInNotification $notification): bool => $notification->device === 'Watchools (tvOS)'
                && (string) $notification->tokenId === (string) $token->getKey()
                && $notification->issueCountry === 'TR',
        );
        Notification::assertCount(1);
    }

    /**
     * @return array<string, array{0: int|null}>
     */
    public static function unusableLifetimes(): array
    {
        return [
            'null' => [null],
            'zero' => [0],
            'negative' => [-5],
        ];
    }

    /**
     * A published block that omits the lifetime would otherwise mint a token that is already expired, after the code
     * is spent.
     */
    #[DataProvider('unusableLifetimes')]
    public function test_an_unusable_token_lifetime_falls_back_to_ninety_days(?int $minutes): void
    {
        config()->set('magic-starter.device_code.token_lifetime_minutes', $minutes);
        $deviceCode = $this->seedRow(status: DeviceCodeStatus::APPROVED, user: $this->makeUser());

        $plain = (string) $this->poll($deviceCode)->assertOk()->json('data.token');
        $token = Sanctum::personalAccessTokenModel()::findToken($plain);

        $this->assertTrue($token?->expires_at?->equalTo(now()->addMinutes(129600)));
    }

    public function test_without_configured_abilities_the_token_can_only_be_a_device(): void
    {
        config()->set('magic-starter.device_code.token_abilities', null);
        config()->set('magic-starter.required_ability', null);
        $deviceCode = $this->seedRow(status: DeviceCodeStatus::APPROVED, user: $this->makeUser());

        $plain = (string) $this->poll($deviceCode)->assertOk()->json('data.token');

        $this->assertSame([
            'device',
            MagicStarter::OPENED_SESSION_ABILITY,
        ], Sanctum::personalAccessTokenModel()::findToken($plain)?->abilities);

        $this->withToken($plain)->getJson('/auth/device/BCDF-GHJK')->assertForbidden();
    }

    public function test_without_configured_abilities_the_token_carries_the_required_ability(): void
    {
        config()->set('magic-starter.device_code.token_abilities', null);
        config()->set('magic-starter.required_ability', 'app');
        $deviceCode = $this->seedRow(status: DeviceCodeStatus::APPROVED, user: $this->makeUser());

        $plain = (string) $this->poll($deviceCode)->assertOk()->json('data.token');

        $this->assertSame([
            'app',
            MagicStarter::OPENED_SESSION_ABILITY,
        ], Sanctum::personalAccessTokenModel()::findToken($plain)?->abilities);
    }

    public function test_configured_abilities_win_over_the_required_ability(): void
    {
        config()->set('magic-starter.device_code.token_abilities', [
            'tv',
            'read',
        ]);
        config()->set('magic-starter.required_ability', 'app');
        $deviceCode = $this->seedRow(status: DeviceCodeStatus::APPROVED, user: $this->makeUser());

        $plain = (string) $this->poll($deviceCode)->assertOk()->json('data.token');

        $this->assertSame([
            'tv',
            'read',
            MagicStarter::OPENED_SESSION_ABILITY,
        ], Sanctum::personalAccessTokenModel()::findToken($plain)?->abilities);
    }

    /**
     * The token is committed before the notice goes; a failing dispatch must not cost the device the token it can
     * never fetch again.
     */
    public function test_a_failing_notification_still_answers_the_committed_token(): void
    {
        Exceptions::fake();
        Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('Mail transport is down.'));
        $deviceCode = $this->seedRow(status: DeviceCodeStatus::APPROVED, user: $this->makeUser());

        $response = $this->poll($deviceCode);

        $response->assertOk();
        $this->assertNoStore($response);
        $this->assertInstanceOf(
            PersonalAccessToken::class,
            Sanctum::personalAccessTokenModel()::findToken((string) $response->json('data.token')),
        );
        $this->assertSame(DeviceCodeStatus::CONSUMED, DeviceCode::query()->sole()->status);
        Exceptions::assertReported(
            fn (RuntimeException $exception): bool => $exception->getMessage() === 'Mail transport is down.',
        );
    }

    public function test_every_poll_after_the_mint_answers_expired_token(): void
    {
        $deviceCode = $this->seedRow(status: DeviceCodeStatus::APPROVED, user: $this->makeUser());

        $this->poll($deviceCode)->assertOk();
        $unknown = $this->poll('never-issued');

        $this->travel(30)->seconds();
        $again = $this->poll($deviceCode);

        $this->assertRefused($again, 'expired_token', tokens: 1);
        $this->assertSame($unknown->getContent(), $again->getContent());
        Notification::assertCount(1);
    }

    public function test_the_token_falls_back_to_the_reported_name_then_a_generic_label(): void
    {
        $user = $this->makeUser();
        $named = $this->seedRow(
            deviceCode: 'named',
            status: DeviceCodeStatus::APPROVED,
            user: $user,
            issueAgent: null,
        );
        $bare = $this->seedRow(
            deviceCode: 'bare',
            status: DeviceCodeStatus::APPROVED,
            user: $user,
            issueAgent: 'curl-ish/1.0',
            reportedName: null,
        );

        $namedToken = Sanctum::personalAccessTokenModel()::findToken((string) $this->poll($named)->json('data.token'));
        $bareToken = Sanctum::personalAccessTokenModel()::findToken((string) $this->poll($bare)->json('data.token'));

        $this->assertSame('Living room', $namedToken?->name);
        $this->assertSame('Device', $bareToken?->name);
    }

    public function test_an_approved_code_whose_user_is_gone_answers_expired_token(): void
    {
        $user = $this->makeUser();
        $deviceCode = $this->seedRow(status: DeviceCodeStatus::APPROVED, user: $user);

        // The foreign key cascades on a real delete; a soft-deleting host or a missed cascade leaves the row.
        Schema::disableForeignKeyConstraints();
        DB::table('users')->delete();
        Schema::enableForeignKeyConstraints();

        $this->assertRefused($this->poll($deviceCode), 'expired_token');
    }

    /**
     * A second poll arriving while the first holds the row (mid-mint) must wait for the lock rather than read the
     * row as still approved; here the holder is a second connection and the waiting poll gives up on a lock
     * timeout, which proves it never reached the token insert. Without `lockForUpdate` the read does not block,
     * the poll inserts a token and only then stalls on the status update.
     */
    public function test_a_poll_cannot_reach_the_mint_while_another_holds_the_row(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Row locks show only on PostgreSQL; run with DB_CONNECTION=pgsql.');
        }

        $user = $this->makeUser();
        $deviceCode = $this->seedRow(status: DeviceCodeStatus::APPROVED, user: $user);

        config()->set('database.connections.device_code_holder', config('database.connections.pgsql'));
        $holder = DB::connection('device_code_holder');
        $holder->beginTransaction();
        $holder->select('select id from device_codes where device_code_hash = ? for update', [
            hash('sha256', $deviceCode),
        ]);

        DB::statement("set lock_timeout = '300ms'");
        $tokenInserts = 0;
        DB::listen(function (QueryExecuted $query) use (&$tokenInserts): void {
            if (str_starts_with($query->sql, 'insert into "personal_access_tokens"')) {
                $tokenInserts++;
            }
        });

        $this->withoutExceptionHandling();

        try {
            $this->poll($deviceCode);
            $this->fail('The poll read a row another transaction holds.');
        } catch (QueryException $exception) {
            // 55P03: lock_not_available, the lock timeout and nothing else.
            $this->assertSame('55P03', $exception->getCode());
        } finally {
            $holder->rollBack();
            $holder->disconnect();
        }

        $this->assertSame(0, $tokenInserts);
        $this->assertSame(0, PersonalAccessToken::query()->count());
        $this->assertSame(DeviceCodeStatus::APPROVED, DeviceCode::query()->sole()->status);
        Notification::assertNothingSent();

        // Released, the row mints exactly once.
        $this->poll($deviceCode)->assertOk();
        $this->assertRefused($this->poll($deviceCode), 'expired_token', tokens: 1);
    }

    private function poll(string $deviceCode, string $agent = self::TV_AGENT, string $ip = '127.0.0.1'): TestResponse
    {
        return $this->withServerVariables([
            'REMOTE_ADDR' => $ip,
        ])->postJson('/auth/device/token', [
            'device_code' => $deviceCode,
        ], [
            'User-Agent' => $agent,
        ]);
    }

    private function assertRefused(TestResponse $response, string $error, int $tokens = 0): void
    {
        $response->assertStatus(400)->assertExactJson([
            'error' => $error,
        ]);
        $this->assertNoStore($response);
        $this->assertSame($tokens, PersonalAccessToken::query()->count());

        if ($tokens === 0) {
            Notification::assertNothingSent();
        }
    }

    private function assertNoStore(TestResponse $response): void
    {
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    /**
     * Seed a row as the issue endpoint and an approval would leave it, and return its plain device code.
     */
    private function seedRow(
        string $deviceCode = 'device-code',
        DeviceCodeStatus $status = DeviceCodeStatus::PENDING,
        ?DeviceCodeTvTestUser $user = null,
        ?Carbon $expiresAt = null,
        ?string $issueAgent = self::TV_AGENT,
        ?string $reportedName = 'Living room',
    ): string {
        $row = DeviceCode::query()->create([
            'user_code' => DeviceUserCodes::draw(),
            'device_code_hash' => hash('sha256', $deviceCode),
            'interval' => 5,
            'issue_ip' => '203.0.113.7',
            'issue_user_agent' => $issueAgent,
            'issue_country' => 'TR',
            'reported_name' => $reportedName,
            'expires_at' => $expiresAt ?? now()->addMinutes(10),
        ]);

        $row->forceFill([
            'status' => $status,
            'user_id' => $user?->getKey(),
            'approved_at' => $status === DeviceCodeStatus::APPROVED ? now() : null,
        ])->save();

        return $deviceCode;
    }

    private function makeUser(): DeviceCodeTvTestUser
    {
        return DeviceCodeTvTestUser::query()->create([
            'name' => 'Jane',
            'email' => 'jane@example.test',
        ]);
    }
}

class DeviceCodeTvTestUser extends Authenticatable
{
    use ConditionallyUsesUuids;
    use HasApiTokens;
    use Notifiable;

    protected $table = 'users';

    protected $guarded = [];
}
