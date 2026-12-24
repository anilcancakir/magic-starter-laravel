<?php

namespace AnilcanCakir\MagicStarter\Tests\Http\Controllers;

use AnilcanCakir\MagicStarter\Contracts\ApprovesDeviceCodes;
use AnilcanCakir\MagicStarter\Enums\DeviceCodeStatus;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Models\DeviceCode;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use AnilcanCakir\MagicStarter\Support\SessionAgent;
use AnilcanCakir\MagicStarter\Support\TwoFactorAuthenticationProvider;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use AnilcanCakir\MagicStarter\Traits\TwoFactorAuthenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\SanctumServiceProvider;

/**
 * Drives the approver's half of the device-code sign-in over HTTP: a signed-in person looks a code up, then approves
 * or denies it. Every request names its source address, because whether a forwarded link may approve is decided by
 * the approver's network against the device's.
 */
class DeviceCodeApprovalTest extends TestCase
{
    private const USER_CODE = 'BCDFGHJK';

    private const DISPLAY_CODE = 'BCDF-GHJK';

    private const DEVICE_CODE = 'device-code';

    private const DEVICE_IP = '198.51.100.7';

    private const OTHER_IP = '203.0.113.9';

    private const TV_AGENT = 'Watchools (Flutter; tvOS)';

    private const PASSWORD = 'correct horse';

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

        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $app['config']->set('magic-starter.features', [
            Features::deviceCode(),
        ]);
        $app['config']->set('magic-starter.device_code.token_abilities', [
            'app',
        ]);
        $app['config']->set('auth.providers.users.model', DeviceCodeApprovalTestUser::class);
        $app['config']->set('magic-starter.models.user', DeviceCodeApprovalTestUser::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::useUserModel(DeviceCodeApprovalTestUser::class);

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->boolean('is_guest')->default(false);
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->timestamp('deletion_scheduled_at')->nullable();
            $table->timestamp('orphaned_at')->nullable();
            $table->timestamps();
        });

        (require __DIR__ . '/../../../database/migrations/create_personal_access_tokens_table.php')->up();
        (require __DIR__ . '/../../../database/migrations/create_device_codes_table.php')->up();

        Notification::fake();
        $this->freezeSecond();
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();

        parent::tearDown();
    }

    public function test_lookup_describes_the_device_without_its_secrets(): void
    {
        $this->seedRow();
        $user = $this->makeUser();

        $response = $this->lookup($user, ip: self::DEVICE_IP, country: 'de');

        $this->assertSame('Watchools', SessionAgent::parse(self::TV_AGENT)['app']);
        $response->assertOk()->assertExactJson([
            'user_code' => self::DISPLAY_CODE,
            'device' => [
                'agent' => SessionAgent::parse(self::TV_AGENT),
                'reported_name' => 'Living room',
            ],
            'issued_at' => DeviceCode::query()->sole()->created_at?->toJSON(),
            'issue_country' => 'TR',
            'approver_country' => 'DE',
            'same_network' => true,
        ]);

        $body = (string) $response->getContent();

        $this->assertStringNotContainsString(self::DEVICE_IP, $body);
        $this->assertStringNotContainsString(hash('sha256', self::DEVICE_CODE), $body);
        $this->assertStringNotContainsString(self::TV_AGENT, $body);
    }

    public function test_lookup_reads_a_typed_code_in_any_case_and_with_any_separator(): void
    {
        $this->seedRow();

        $this->lookup($this->makeUser(), code: 'bcdf ghjk', ip: self::OTHER_IP, country: 'XX')
            ->assertOk()
            ->assertJsonPath('user_code', self::DISPLAY_CODE)
            ->assertJsonPath('approver_country', null)
            ->assertJsonPath('same_network', false);
    }

    public function test_a_code_of_the_hosts_own_shape_is_found_approved_and_polled(): void
    {
        config()->set('magic-starter.device_code.user_code', [
            'alphabet' => '23456789abcdefghjkmnpqrstuvwxyz',
            'length' => 6,
            'group' => 0,
        ]);
        $this->seedRow('k7m2xp');
        $user = $this->makeUser();

        $this->lookup($user, code: 'K7M2XP')->assertOk()->assertJsonPath('user_code', 'k7m2xp');

        $this->withToken($this->tokenFor($user))
            ->postJson('/auth/device/K7M-2XP/approve', ['entry' => 'typed'])
            ->assertNoContent();

        $this->poll()->assertOk()->assertJsonPath('data.user.id', $user->getKey());
    }

    public function test_lookup_has_no_side_effect(): void
    {
        $this->seedRow();
        $before = DeviceCode::query()->sole()->getAttributes();

        $this->travel(5)->seconds();
        $this->lookup($this->makeUser())->assertOk();

        $this->assertSame($before, DeviceCode::query()->sole()->getAttributes());
        $this->assertRefusedPoll('authorization_pending');
    }

    public function test_unknown_expired_and_decided_codes_answer_the_same_bytes(): void
    {
        $user = $this->makeUser();
        $this->seedRow(code: 'CCCCCCCC', deviceCode: 'expired', expiresAt: now()->subSecond());
        $this->seedRow(code: 'DDDDDDDD', deviceCode: 'approved', status: DeviceCodeStatus::APPROVED, user: $user);
        $this->seedRow(code: 'FFFFFFFF', deviceCode: 'denied', status: DeviceCodeStatus::DENIED, user: $user);
        $this->seedRow(code: 'GGGGGGGG', deviceCode: 'consumed', status: DeviceCodeStatus::CONSUMED, user: $user);

        $unknown = $this->lookup($user, code: 'ZZZZ-ZZZZ');
        $unknown->assertNotFound()->assertExactJson([
            'error' => 'invalid_code',
        ]);

        foreach (['CCCC-CCCC', 'DDDD-DDDD', 'FFFF-FFFF', 'GGGG-GGGG'] as $code) {
            $this->app['auth']->forgetGuards();
            $response = $this->lookup($user, code: $code);

            $response->assertNotFound();
            $this->assertSame($unknown->getContent(), $response->getContent());
        }
    }

    public function test_an_app_token_cannot_look_up_approve_or_deny(): void
    {
        $this->seedRow();
        $token = $this->makeUser()->createToken('tv', ['app'])->plainTextToken;

        $this->withToken($token)->getJson($this->path())->assertForbidden();
        $this->withToken($token)->postJson($this->path('approve'), [
            'entry' => 'typed',
        ])->assertForbidden();
        $this->withToken($token)->postJson($this->path('deny'))->assertForbidden();

        $this->assertSame(DeviceCodeStatus::PENDING, DeviceCode::query()->sole()->status);
    }

    /**
     * The decision gate answers before any validation: a token that may not decide learns nothing about the step-up
     * or the body, whatever it sends.
     */
    public function test_an_app_token_is_refused_before_the_step_up_and_the_body_are_judged(): void
    {
        $this->seedRow();
        $token = $this->makeUser(twoFactor: true)->createToken('tv', ['app'])->plainTextToken;

        $this->withToken($token)->postJson($this->path('approve'), [
            'entry' => 'typed',
        ])->assertForbidden()->assertExactJson([
            'error' => 'forbidden',
        ]);
        $this->withToken($token)->postJson($this->path('approve'), [
            'entry' => 'typed',
            'password' => 'wrong',
        ])->assertForbidden();
        $this->withToken($token)->postJson($this->path('approve'))->assertForbidden();

        $this->assertSame(DeviceCodeStatus::PENDING, DeviceCode::query()->sole()->status);
    }

    public function test_a_guest_account_cannot_look_up_approve_or_deny(): void
    {
        $this->seedRow();
        $guest = DeviceCodeApprovalTestUser::query()->create([
            'name' => 'Guest',
            'is_guest' => true,
        ]);

        $this->lookup($guest)->assertForbidden();
        $this->approve($guest, entry: 'typed')->assertForbidden();
        $this->deny($guest)->assertForbidden();

        $this->assertSame(DeviceCodeStatus::PENDING, DeviceCode::query()->sole()->status);
    }

    public function test_an_unauthenticated_caller_is_refused(): void
    {
        $this->seedRow();

        $this->getJson($this->path())->assertUnauthorized();
        $this->postJson($this->path('approve'), [
            'entry' => 'typed',
        ])->assertUnauthorized();
    }

    public function test_a_token_older_than_the_configured_age_cannot_decide(): void
    {
        config()->set('magic-starter.device_code.max_token_age', 300);
        $this->seedRow();
        $token = $this->makeUser()->createToken('phone')->plainTextToken;

        $this->travel(299)->seconds();
        $this->withToken($token)->getJson($this->path())->assertOk();

        $this->travel(2)->seconds();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson($this->path())->assertForbidden();
        $this->withToken($token)->postJson($this->path('approve'), [
            'entry' => 'typed',
        ])->assertForbidden();

        $this->assertSame(DeviceCodeStatus::PENDING, DeviceCode::query()->sole()->status);
    }

    public function test_approving_binds_the_code_to_the_approver_and_the_poll_mints(): void
    {
        $this->seedRow();
        $user = $this->makeUser();

        $this->approve($user, entry: 'typed')->assertNoContent();

        $row = DeviceCode::query()->sole();

        $this->assertSame(DeviceCodeStatus::APPROVED, $row->status);
        $this->assertSame($user->getKey(), $row->user_id);
        $this->assertTrue($row->approved_at?->equalTo(now()));

        $this->poll()->assertOk()->assertJsonPath('data.user.id', $user->getKey());
    }

    public function test_a_forwarded_link_from_another_network_must_be_typed(): void
    {
        $this->seedRow();
        $user = $this->makeUser();

        $this->approve($user, entry: 'link', ip: self::OTHER_IP)
            ->assertStatus(422)
            ->assertExactJson([
                'error' => 'code_must_be_typed',
            ]);
        $this->assertSame(DeviceCodeStatus::PENDING, DeviceCode::query()->sole()->status);
        $this->assertRefusedPoll('authorization_pending');

        $this->app['auth']->forgetGuards();
        $this->approve($user, entry: 'typed', ip: self::OTHER_IP)->assertNoContent();
        $this->assertSame(DeviceCodeStatus::APPROVED, DeviceCode::query()->sole()->status);
    }

    public function test_a_link_from_the_devices_own_network_approves(): void
    {
        $this->seedRow();

        $this->approve($this->makeUser(), entry: 'link', ip: self::DEVICE_IP)->assertNoContent();

        $this->assertSame(DeviceCodeStatus::APPROVED, DeviceCode::query()->sole()->status);
    }

    public function test_one_ipv6_64_is_one_network(): void
    {
        $this->seedRow(issueIp: '2001:db8:1:2::5');
        $user = $this->makeUser();

        $this->lookup($user, ip: '2001:db8:1:2:ffff::1')->assertJsonPath('same_network', true);

        $this->app['auth']->forgetGuards();
        $this->approve($user, entry: 'link', ip: '2001:db8:1:3::1')
            ->assertStatus(422)
            ->assertJsonPath('error', 'code_must_be_typed');

        $this->app['auth']->forgetGuards();
        $this->approve($user, entry: 'link', ip: '2001:db8:1:2:ffff::1')->assertNoContent();
    }

    public function test_approving_requires_a_known_entry(): void
    {
        $this->seedRow();

        $this->approve($this->makeUser(), entry: null)->assertStatus(422)->assertJsonValidationErrors('entry');
        $this->app['auth']->forgetGuards();
        $this->approve($this->makeUser(email: 'b@example.test'), entry: 'scanned')
            ->assertStatus(422)
            ->assertJsonValidationErrors('entry');

        $this->assertSame(DeviceCodeStatus::PENDING, DeviceCode::query()->sole()->status);
    }

    public function test_a_two_factor_account_steps_up_with_its_password(): void
    {
        $this->seedRow();
        $user = $this->makeUser(twoFactor: true);

        $this->approve($user, entry: 'typed')
            ->assertStatus(423)
            ->assertExactJson([
                'error' => 'step_up_required',
            ]);

        $this->app['auth']->forgetGuards();
        $this->approve($user, entry: 'typed', proof: [
            'password' => 'wrong',
        ])->assertStatus(422)->assertJsonValidationErrors('password');

        $this->assertSame(DeviceCodeStatus::PENDING, DeviceCode::query()->sole()->status);

        $this->app['auth']->forgetGuards();
        $this->approve($user, entry: 'typed', proof: [
            'password' => self::PASSWORD,
        ])->assertNoContent();

        $this->assertSame(DeviceCodeStatus::APPROVED, DeviceCode::query()->sole()->status);
    }

    public function test_a_password_less_two_factor_account_steps_up_with_its_code(): void
    {
        $this->seedRow();
        $user = $this->makeUser(password: null, twoFactor: true);

        $this->approve($user, entry: 'typed')
            ->assertStatus(423)
            ->assertExactJson([
                'error' => 'step_up_required',
            ]);

        $this->app['auth']->forgetGuards();
        $this->approve($user, entry: 'typed', proof: [
            'code' => '000000',
        ])->assertStatus(422)->assertJsonValidationErrors('code');

        $otp = app(TwoFactorAuthenticationProvider::class)->engine->getCurrentOtp((string) $user->twoFactorSecret());

        $this->app['auth']->forgetGuards();
        $this->approve($user, entry: 'typed', proof: [
            'code' => $otp,
        ])->assertNoContent();
    }

    public function test_an_account_without_two_factor_needs_no_step_up(): void
    {
        $this->seedRow();

        $this->approve($this->makeUser(), entry: 'typed')->assertNoContent();
    }

    public function test_a_second_approval_answers_invalid_code(): void
    {
        $this->seedRow();
        $user = $this->makeUser();

        $this->approve($user, entry: 'typed')->assertNoContent();

        $this->app['auth']->forgetGuards();
        $this->approve($user, entry: 'typed')->assertNotFound()->assertExactJson([
            'error' => 'invalid_code',
        ]);
    }

    public function test_an_expired_code_cannot_be_approved(): void
    {
        $this->seedRow(expiresAt: now()->subSecond());

        $this->approve($this->makeUser(), entry: 'typed')->assertNotFound()->assertExactJson([
            'error' => 'invalid_code',
        ]);
        $this->assertSame(DeviceCodeStatus::PENDING, DeviceCode::query()->sole()->status);
    }

    /**
     * The select's `expires_at` bound is read before the row lock is granted; the clock moved past the expiry while
     * the decision waited for the lock must still refuse it. The listener advances the clock once the select ran.
     */
    public function test_a_code_that_expires_while_the_decision_waits_for_the_lock_is_not_decided(): void
    {
        $this->seedRow(expiresAt: now()->addSeconds(5));
        $user = $this->makeUser();
        $this->advanceClockAfterTheRowIsRead(seconds: 6);

        $error = app(ApprovesDeviceCodes::class)->approve($user, self::DISPLAY_CODE, true, self::DEVICE_IP);

        $this->assertSame(ApprovesDeviceCodes::INVALID_CODE, $error);
        $this->assertSame(DeviceCodeStatus::PENDING, DeviceCode::query()->sole()->status);

        $this->travelBack();
        $this->freezeSecond();
        $this->seedRow(code: 'CCCCCCCC', deviceCode: 'other', expiresAt: now()->addSeconds(5));
        $this->advanceClockAfterTheRowIsRead(seconds: 6);

        $this->assertFalse(app(ApprovesDeviceCodes::class)->deny($user, 'CCCC-CCCC'));
        $this->assertSame(
            DeviceCodeStatus::PENDING,
            DeviceCode::query()->where('user_code', 'CCCCCCCC')->sole()->status,
        );
    }

    public function test_denying_answers_the_device_access_denied(): void
    {
        $this->seedRow();
        $user = $this->makeUser();

        $this->deny($user)->assertNoContent();

        $row = DeviceCode::query()->sole();

        $this->assertSame(DeviceCodeStatus::DENIED, $row->status);
        $this->assertSame($user->getKey(), $row->user_id);
        $this->assertNull($row->approved_at);
        $this->assertRefusedPoll('access_denied');

        $this->app['auth']->forgetGuards();
        $this->deny($user)->assertNotFound()->assertExactJson([
            'error' => 'invalid_code',
        ]);
        $this->app['auth']->forgetGuards();
        $this->approve($user, entry: 'typed')->assertNotFound();
    }

    public function test_the_eleventh_call_in_ten_minutes_is_refused(): void
    {
        $user = $this->makeUser();

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->app['auth']->forgetGuards();
            $this->lookup($user, code: 'ZZZZ-ZZZZ')->assertNotFound();
        }

        $this->app['auth']->forgetGuards();
        $this->lookup($user, code: 'ZZZZ-ZZZZ')->assertTooManyRequests()->assertExactJson([
            'error' => 'too_many_attempts',
        ]);

        $this->travel(10)->minutes();
        $this->app['auth']->forgetGuards();
        $this->lookup($user, code: 'ZZZZ-ZZZZ')->assertNotFound();
    }

    public function test_the_address_budget_is_shared_by_every_account(): void
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->app['auth']->forgetGuards();
            $this->lookup(
                $this->makeUser(email: "user{$attempt}@example.test"),
                code: 'ZZZZ-ZZZZ',
                ip: '2001:db8:1:2::' . ($attempt + 1),
            )->assertNotFound();
        }

        $this->app['auth']->forgetGuards();
        $this->deny($this->makeUser(email: 'fresh@example.test'), ip: '2001:db8:1:2::ff')->assertTooManyRequests();
    }

    public function test_the_account_budget_follows_it_across_addresses(): void
    {
        $user = $this->makeUser();

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->app['auth']->forgetGuards();
            $this->lookup($user, code: 'ZZZZ-ZZZZ', ip: '192.0.2.' . ($attempt + 1))->assertNotFound();
        }

        $this->app['auth']->forgetGuards();
        $this->approve($user, entry: 'typed', ip: '192.0.2.99')->assertTooManyRequests();
    }

    private function lookup(
        DeviceCodeApprovalTestUser $user,
        string $code = self::DISPLAY_CODE,
        string $ip = self::DEVICE_IP,
        ?string $country = null,
    ): TestResponse {
        $headers = $country === null ? [] : [
            'CF-IPCountry' => $country,
        ];

        return $this->withToken($this->tokenFor($user))
            ->withServerVariables([
                'REMOTE_ADDR' => $ip,
            ])
            ->getJson('/auth/device/' . rawurlencode($code), $headers);
    }

    /**
     * @param  array<string, string>  $proof
     */
    private function approve(
        DeviceCodeApprovalTestUser $user,
        ?string $entry,
        string $ip = self::DEVICE_IP,
        array $proof = [],
    ): TestResponse {
        $body = $entry === null ? $proof : [
            'entry' => $entry,
            ...$proof,
        ];

        return $this->withToken($this->tokenFor($user))
            ->withServerVariables([
                'REMOTE_ADDR' => $ip,
            ])
            ->postJson($this->path('approve'), $body);
    }

    private function deny(DeviceCodeApprovalTestUser $user, string $ip = self::DEVICE_IP): TestResponse
    {
        return $this->withToken($this->tokenFor($user))
            ->withServerVariables([
                'REMOTE_ADDR' => $ip,
            ])
            ->postJson($this->path('deny'));
    }

    private function poll(): TestResponse
    {
        return $this->withServerVariables([
            'REMOTE_ADDR' => self::DEVICE_IP,
        ])->postJson('/auth/device/token', [
            'device_code' => self::DEVICE_CODE,
        ]);
    }

    private function assertRefusedPoll(string $error): void
    {
        $this->poll()->assertStatus(400)->assertExactJson([
            'error' => $error,
        ]);
    }

    private function advanceClockAfterTheRowIsRead(int $seconds): void
    {
        $advanced = false;

        DB::listen(function (QueryExecuted $query) use (&$advanced, $seconds): void {
            if ($advanced || ! str_starts_with($query->sql, 'select') || ! str_contains($query->sql, 'device_codes')) {
                return;
            }

            $advanced = true;
            $this->travel($seconds)->seconds();
        });
    }

    private function path(?string $action = null): string
    {
        return '/auth/device/' . self::DISPLAY_CODE . ($action === null ? '' : '/' . $action);
    }

    private function tokenFor(DeviceCodeApprovalTestUser $user): string
    {
        return $user->createToken('phone')->plainTextToken;
    }

    private function seedRow(
        string $code = self::USER_CODE,
        string $deviceCode = self::DEVICE_CODE,
        DeviceCodeStatus $status = DeviceCodeStatus::PENDING,
        ?DeviceCodeApprovalTestUser $user = null,
        ?Carbon $expiresAt = null,
        string $issueIp = self::DEVICE_IP,
    ): void {
        $row = DeviceCode::query()->create([
            'user_code' => $code,
            'device_code_hash' => hash('sha256', $deviceCode),
            'interval' => 5,
            'issue_ip' => $issueIp,
            'issue_user_agent' => self::TV_AGENT,
            'issue_country' => 'TR',
            'reported_name' => 'Living room',
            'expires_at' => $expiresAt ?? now()->addMinutes(10),
        ]);

        $row->forceFill([
            'status' => $status,
            'user_id' => $user?->getKey(),
            'approved_at' => $status === DeviceCodeStatus::APPROVED ? now() : null,
        ])->save();
    }

    private function makeUser(
        string $email = 'jane@example.test',
        ?string $password = self::PASSWORD,
        bool $twoFactor = false,
    ): DeviceCodeApprovalTestUser {
        return DeviceCodeApprovalTestUser::query()->create([
            'name' => 'Jane',
            'email' => $email,
            'password' => $password === null ? null : Hash::make($password),
            'two_factor_secret' => $twoFactor
                ? encrypt(app(TwoFactorAuthenticationProvider::class)->generateSecretKey())
                : null,
            'two_factor_confirmed_at' => $twoFactor ? now() : null,
        ]);
    }
}

class DeviceCodeApprovalTestUser extends Authenticatable
{
    use ConditionallyUsesUuids;
    use HasApiTokens;
    use Notifiable;
    use TwoFactorAuthenticatable;

    protected $table = 'users';

    protected $guarded = [];
}
