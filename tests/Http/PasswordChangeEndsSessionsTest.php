<?php

namespace AnilcanCakir\MagicStarter\Tests\Http;

use AnilcanCakir\MagicStarter\Contracts\ApprovesDeviceCodes;
use AnilcanCakir\MagicStarter\Contracts\ConfirmsPendingEmails;
use AnilcanCakir\MagicStarter\Contracts\ResolvesOtpUsers;
use AnilcanCakir\MagicStarter\Contracts\RevokesApiTokens;
use AnilcanCakir\MagicStarter\Contracts\UpdatesUserPasswords;
use AnilcanCakir\MagicStarter\Contracts\UpdatesUserProfiles;
use AnilcanCakir\MagicStarter\Enums\DeviceCodeStatus;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Models\DeviceCode;
use AnilcanCakir\MagicStarter\Models\PushDevice;
use AnilcanCakir\MagicStarter\Notifications\PendingEmailNotification;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use AnilcanCakir\MagicStarter\Support\PendingEmail;
use AnilcanCakir\MagicStarter\Support\TwoFactorAuthenticationProvider;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use AnilcanCakir\MagicStarter\Traits\HasGuestSupport;
use AnilcanCakir\MagicStarter\Traits\HasProfilePhoto;
use AnilcanCakir\MagicStarter\Traits\HasSocialAccounts;
use AnilcanCakir\MagicStarter\Traits\MustVerifyEmail as VerifiesEmail;
use AnilcanCakir\MagicStarter\Traits\TwoFactorAuthenticatable;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\SanctumServiceProvider;
use Laravel\Sanctum\TransientToken;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * With `pending-email` on, a password change leaves only the session that made it, and a change, a reset and a
 * claim drop a pending email change.
 */
final class PasswordChangeEndsSessionsTest extends TestCase
{
    private const EMAIL = 'ada@example.com';

    private const PASSWORD = 'Password-123';

    private const CHANGE = [
        'current_password' => self::PASSWORD,
        'password' => 'New-Password-123',
        'password_confirmation' => 'New-Password-123',
    ];

    private const TOTP_SECRET = 'ORUGS4ZANFZSAYJA';

    private bool $featureOn = true;

    private bool $usesUuids = true;

    /**
     * @param  Application  $app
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
        $app['config']->set('auth.providers.users.model', PasswordChangeTestUser::class);
        $app['config']->set('magic-starter.models.user', PasswordChangeTestUser::class);
        // SQLite leaves the cascade from a token to its push device off otherwise.
        $app['config']->set('database.connections.testing.foreign_key_constraints', true);
        $app['config']->set('magic-starter.use_uuids', $this->usesUuids);
        $app['config']->set('magic-starter.features', [
            Features::deviceCode(),
            Features::signInHandoff(),
            Features::twoFactorAuthentication(),
            ...$this->featureOn ? [Features::pendingEmail()] : [],
        ]);
    }

    /**
     * An attribute's method runs before `defineEnvironment()`, so it only picks what that sets.
     */
    protected function featureOff(): void
    {
        $this->featureOn = false;
    }

    protected function integerKeys(): void
    {
        $this->usesUuids = false;
    }

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::useUserModel(PasswordChangeTestUser::class);
        Notification::fake();
        Model::shouldBeStrict();

        foreach ([
            'create_users_table',
            'create_personal_access_tokens_table',
            'add_guest_and_phone_fields_to_users_table',
            'add_localization_fields_to_users_table',
            'add_profile_photo_path_to_users_table',
            'add_two_factor_columns_to_users_table',
            'add_deletion_columns_to_users_table',
            'create_social_accounts_table',
            'create_push_devices_table',
            'add_personal_access_token_id_to_push_devices_table',
            'create_device_codes_table',
            ...$this->featureOn ? ['add_pending_email_to_users_table'] : [],
        ] as $migration) {
            (require __DIR__ . "/../../database/migrations/{$migration}.php")->up();
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->string('phone')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Model::shouldBeStrict(false);
        PasswordChangeTestUser::flushEventListeners();
        Model::clearBootedModels();
        MagicStarter::reset();

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // The sessions
    // ------------------------------------------------------------------

    public function test_a_password_change_keeps_only_the_session_that_made_it(): void
    {
        $this->assertOnlyTheCallersSessionStays();
    }

    #[DefineEnvironment('integerKeys')]
    public function test_a_password_change_keeps_only_the_session_that_made_it_with_integer_keys(): void
    {
        $this->assertOnlyTheCallersSessionStays();
        $this->assertIsInt(PasswordChangeTestUser::query()->firstOrFail()->getKey());
    }

    public function test_an_approved_device_code_ends_and_an_undecided_one_stays(): void
    {
        $ada = $this->makeUser();
        $eve = $this->makeUser(['email' => 'eve@example.com']);
        $this->approveDevice($ada, 'BCDFGHJK');
        $this->approveDevice($eve, 'LMNPQRST');
        $this->openDeviceCode('VWXZBCDF');

        $this->change($this->token($ada))->assertOk();

        $this->poll('BCDFGHJK')->assertBadRequest()->assertJsonPath('error', 'expired_token');
        $this->poll('VWXZBCDF')->assertBadRequest()->assertJsonPath('error', 'authorization_pending');
        $this->poll('LMNPQRST')->assertOk();
    }

    public function test_a_two_factor_challenge_issued_before_the_change_is_refused(): void
    {
        $ada = $this->makeUser([
            'two_factor_secret' => encrypt(self::TOTP_SECRET),
            'two_factor_confirmed_at' => now(),
        ]);
        $challenge = $this->postJson('/auth/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])
            ->assertOk()
            ->json('two_factor_token');

        $this->change($this->token($ada))->assertOk();

        $this->postJson('/auth/two-factor-challenge', [
            'two_factor_token' => $challenge,
            'code' => app(TwoFactorAuthenticationProvider::class)->engine->getCurrentOtp(self::TOTP_SECRET),
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'two_factor_token' => 'Two-factor authentication token has expired.',
        ]);
    }

    public function test_a_handoff_code_issued_before_the_change_is_refused_and_a_later_one_works(): void
    {
        $token = $this->token($this->makeUser());
        $before = $this->send($token, 'POST', '/auth/handoff')->assertCreated()->json('data.code');

        $this->change($token)->assertOk();
        $after = $this->send($token, 'POST', '/auth/handoff')->assertCreated()->json('data.code');

        $this->postJson('/auth/handoff/exchange', ['code' => $before])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'handoff_expired');
        $this->postJson('/auth/handoff/exchange', ['code' => $after])->assertOk();
    }

    /**
     * @return array<string, array{Closure(PasswordChangeTestUser): mixed}>
     */
    public static function callersWithoutAToken(): array
    {
        return [
            'a cookie session' => [fn (PasswordChangeTestUser $user) => $user->withAccessToken(new TransientToken)],
            'no session at all' => [fn (PasswordChangeTestUser $user) => null],
        ];
    }

    /**
     * @param  Closure(PasswordChangeTestUser): mixed  $signIn
     */
    #[DataProvider('callersWithoutAToken')]
    public function test_every_token_ends_when_the_caller_has_none(Closure $signIn): void
    {
        $ada = $this->makeUser();
        $this->token($ada);
        $this->token($ada);
        $eve = $this->makeUser(['email' => 'eve@example.com']);
        $this->token($eve);
        $signIn($ada);

        $this->updatePassword($ada);

        $this->assertSame([0, 1], [$ada->tokens()->count(), $eve->tokens()->count()]);
    }

    public function test_the_callers_user_goes_on_with_the_new_sign_in_stamp(): void
    {
        $ada = $this->makeUser(['remember_token' => 'before'])->fresh();

        $this->updatePassword($ada);

        $stored = $ada->fresh();
        $this->assertNotSame('before', $stored->getRememberToken());
        $this->assertSame($stored->getRememberToken(), $ada->getRememberToken());
        $this->assertFalse($ada->isDirty());
        $this->assertTrue($ada->wasChanged('password'));

        app(UpdatesUserProfiles::class)->update($ada, ['name' => 'Renamed']);
        $this->assertSame('Renamed', $ada->fresh()->name);
    }

    public function test_the_rows_are_locked_in_the_order_the_package_uses(): void
    {
        $ada = $this->makeUser();
        $this->token($ada);
        $touched = [];
        DB::listen(function (QueryExecuted $query) use (&$touched): void {
            if (preg_match('/(?:from|update) "(users|device_codes|personal_access_tokens)"/', $query->sql, $match)) {
                $touched[] = $match[1];
            }
        });

        $this->updatePassword($ada);

        $this->assertSame(['users', 'device_codes', 'personal_access_tokens'], array_values(array_unique($touched)));
    }

    // ------------------------------------------------------------------
    // Revocation is the host's to replace
    // ------------------------------------------------------------------

    public function test_a_hosts_own_revocation_is_asked_for_each_other_token(): void
    {
        $revoker = new class implements RevokesApiTokens
        {
            /**
             * @var list<string|null>
             */
            public array $asked = [];

            public function revoke(AuthenticatableContract $user, ?string $tokenId = null): void
            {
                $this->asked[] = $tokenId;
            }
        };
        $this->app->instance(RevokesApiTokens::class, $revoker);
        $ada = $this->makeUser();
        $caller = $this->token($ada);
        $others = [
            (string) $ada->createToken('b')->accessToken->getKey(),
            (string) $ada->createToken('c')->accessToken->getKey(),
        ];

        $this->change($caller)->assertOk();

        $this->assertEqualsCanonicalizing($others, $revoker->asked);
    }

    public function test_a_revocation_that_fails_leaves_everything_as_it_was(): void
    {
        $this->app->instance(RevokesApiTokens::class, new class implements RevokesApiTokens
        {
            public function revoke(AuthenticatableContract $user, ?string $tokenId = null): void
            {
                throw new RuntimeException('The revocation failed.');
            }
        });
        $ada = $this->makeUser()->fresh();
        $this->startPendingEmail($ada);
        $this->approveDevice($ada, 'BCDFGHJK');
        $this->token($ada);
        $ada = $ada->fresh();
        $before = $this->row($ada);

        try {
            $this->updatePassword($ada);
            $this->fail('The failure did not surface.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The revocation failed.', $exception->getMessage());
        }

        $this->assertEquals($before, $this->row($ada));
        $this->assertSame(1, DeviceCode::query()->where('status', DeviceCodeStatus::APPROVED)->count());
        $this->assertSame($before->password, $ada->password);
        $this->assertSame((string) $before->remember_token, (string) $ada->getRememberToken());
    }

    public function test_a_change_a_model_event_stops_ends_nothing(): void
    {
        $ada = $this->makeUser();
        $this->token($ada);
        PasswordChangeTestUser::updating(fn (): bool => false);

        $this->updatePassword($ada);

        $this->assertSame(1, $ada->tokens()->count());
        $this->assertTrue(Hash::check(self::PASSWORD, $this->row($ada)->password));
    }

    // ------------------------------------------------------------------
    // Nothing ends without a real change
    // ------------------------------------------------------------------

    public function test_a_wrong_current_password_ends_nothing(): void
    {
        $ada = $this->makeUser();
        $other = $this->token($ada);
        $before = $this->row($ada);

        $this->send($this->token($ada), 'PUT', '/user/password', [
            ...self::CHANGE,
            'current_password' => 'Wrong-123',
        ])->assertUnprocessable()->assertJsonValidationErrors(['current_password']);

        $this->assertEquals($before, $this->row($ada));
        $this->assertSignedIn($other);
    }

    public function test_the_first_password_of_a_guest_keeps_its_sessions_and_its_pending_email(): void
    {
        $guest = PasswordChangeTestUser::query()->forceCreate([
            'name' => 'Guest',
            'is_guest' => true,
            'device_id' => 'device-1',
        ]);
        $other = $this->token($guest);
        $link = $this->startPendingEmail($guest);
        $rememberToken = $this->row($guest)->remember_token;

        $this->send($this->token($guest), 'PUT', '/user/password', [
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertOk();

        $this->assertSignedIn($other);
        $this->assertSame($rememberToken, $this->row($guest)->remember_token);
        $this->open($link)->assertOk();
        $row = $this->row($guest);
        $this->assertSame(['new@example.com', false], [$row->email, (bool) $row->is_guest]);
    }

    public function test_a_later_password_of_a_guest_ends_its_other_sessions(): void
    {
        $guest = PasswordChangeTestUser::query()->forceCreate([
            'name' => 'Guest',
            'is_guest' => true,
            'password' => Hash::make(self::PASSWORD),
        ]);
        $other = $this->token($guest);

        $this->change($this->token($guest))->assertOk();

        $this->assertSignedOut($other);
    }

    #[DefineEnvironment('featureOff')]
    public function test_nothing_ends_with_the_feature_off(): void
    {
        $ada = $this->makeUser(['remember_token' => 'before']);
        $other = $this->token($ada);
        $this->approveDevice($ada, 'BCDFGHJK');

        $this->change($this->token($ada))->assertOk();

        $this->assertTrue(Hash::check('New-Password-123', $this->row($ada)->password));
        $this->assertSame('before', $this->row($ada)->remember_token);
        $this->assertSignedIn($other);
        $this->poll('BCDFGHJK')->assertOk();
    }

    // ------------------------------------------------------------------
    // The pending email change
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{Closure(self): void}>
     */
    public static function endings(): array
    {
        return [
            'a password change' => [function (self $test): void {
                $test->change($test->token($test->stored()))->assertOk();
            }],
            'a password reset' => [function (self $test): void {
                $test->resetPassword()->assertOk();
            }],
            'a claim' => [function (self $test): void {
                $claimed = app(ResolvesOtpUsers::class)->resolve('email', self::EMAIL, null, request());
                $test->assertNotNull($claimed?->email_verified_at);
                $test->assertNull($claimed->password);
            }],
        ];
    }

    /**
     * @param  Closure(self): void  $end
     */
    #[DataProvider('endings')]
    public function test_a_link_mailed_before_it_no_longer_moves_the_account(Closure $end): void
    {
        $ada = $this->makeUser(['email_verified_at' => null]);
        $link = $this->startPendingEmail($ada);

        $end($this);

        $this->open($link)->assertForbidden();
        $row = $this->row($ada);
        $this->assertSame(
            [self::EMAIL, null, null, null],
            [$row->email, $row->pending_email, $row->pending_email_secret, $row->pending_email_expires_at],
        );
    }

    public function test_a_password_change_drops_a_pending_email_started_after_its_user_was_loaded(): void
    {
        $loaded = $this->makeUser()->fresh();
        $link = $this->startPendingEmail($loaded->fresh());

        $this->updatePassword($loaded);

        $this->open($link)->assertForbidden();
        $this->assertSame(self::EMAIL, $this->row($loaded)->email);
    }

    public function test_a_password_reset_drops_a_pending_email_started_after_its_user_was_loaded(): void
    {
        $ada = $this->makeUser();
        $pending = null;
        // The token check loads the account first, then the broker.
        $loads = 2;
        PasswordChangeTestUser::retrieved(function () use (&$loads, &$pending): void {
            if (--$loads === 0) {
                $user = $this->stored();
                $pending = PendingEmail::start($user, 'new@example.com');
                $user->save();
            }
        });

        $this->resetPassword()->assertOk();

        $this->assertNotNull($pending);
        $this->assertFalse(
            app(ConfirmsPendingEmails::class)->confirmLink((string) $ada->getKey(), (string) $pending->secret),
        );
        $this->assertSame(self::EMAIL, $this->row($ada)->email);
    }

    // ------------------------------------------------------------------
    // Requests that were running
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{Closure(PasswordChangeTestUser): mixed}>
     */
    public static function writers(): array
    {
        return [
            'a second password change' => [
                fn (PasswordChangeTestUser $user) => app(UpdatesUserPasswords::class)->update($user, [
                    ...self::CHANGE,
                    'password' => 'Other-Password-123',
                    'password_confirmation' => 'Other-Password-123',
                ]),
            ],
            'an email change' => [
                fn (PasswordChangeTestUser $user) => app(UpdatesUserProfiles::class)->update($user, [
                    'email' => 'other@example.com',
                ]),
            ],
            'a confirm' => [
                fn (PasswordChangeTestUser $user) => app(ConfirmsPendingEmails::class)->confirmCode($user, '123456'),
            ],
        ];
    }

    /**
     * @param  Closure(PasswordChangeTestUser): mixed  $write
     */
    #[DataProvider('writers')]
    public function test_a_request_that_loaded_the_user_before_the_change_changes_nothing(Closure $write): void
    {
        $ada = $this->makeUser();
        $this->startPendingEmail($ada);
        $changing = $ada->fresh();
        $stale = $ada->fresh();
        $this->updatePassword($changing);
        $before = $this->row($ada);

        try {
            $write($stale);
            $this->fail('The write was not refused.');
        } catch (AuthenticationException) {
            $this->assertEquals($before, $this->row($ada));
        }
    }

    // ------------------------------------------------------------------

    private function assertOnlyTheCallersSessionStays(): void
    {
        $ada = $this->makeUser();
        $eve = $this->makeUser(['email' => 'eve@example.com']);
        [$caller, $second, $third, $bystander] = [
            $this->token($ada),
            $this->token($ada),
            $this->token($ada),
            $this->token($eve),
        ];

        foreach ($ada->tokens()->get() as $token) {
            PushDevice::query()->forceCreate([
                'user_id' => $ada->getKey(),
                'personal_access_token_id' => $token->getKey(),
                'subscription_id' => 'sub-' . $token->getKey(),
                'reachability' => PushDevice::REACHABLE,
                'captured_at' => now(),
                'reported_at' => now(),
            ]);
        }

        $this->change($caller)->assertOk()->assertExactJson([
            'data' => null,
            'message' => __('magic-starter::profile.password_updated'),
        ]);

        $this->assertTrue(Hash::check('New-Password-123', $this->row($ada)->password));
        $this->assertSignedOut($second);
        $this->assertSignedOut($third);
        $this->assertSignedIn($caller);
        $this->assertSignedIn($bystander);
        $this->assertSame(
            ['sub-' . explode('|', $caller)[0]],
            DB::table('push_devices')->pluck('subscription_id')->all(),
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeUser(array $attributes = []): PasswordChangeTestUser
    {
        return PasswordChangeTestUser::query()->forceCreate([
            'name' => 'Ada',
            'email' => self::EMAIL,
            'email_verified_at' => now(),
            'password' => Hash::make(self::PASSWORD),
            ...$attributes,
        ])->fresh();
    }

    private function stored(): PasswordChangeTestUser
    {
        return PasswordChangeTestUser::query()->where('email', self::EMAIL)->sole();
    }

    private function row(PasswordChangeTestUser $user): \stdClass
    {
        return DB::table('users')->where('id', $user->getKey())->sole();
    }

    private function token(PasswordChangeTestUser $user): string
    {
        return $user->createToken('test')->plainTextToken;
    }

    private function change(string $token): TestResponse
    {
        return $this->send($token, 'PUT', '/user/password', self::CHANGE);
    }

    private function updatePassword(PasswordChangeTestUser $user): void
    {
        app(UpdatesUserPasswords::class)->update($user, self::CHANGE);
    }

    private function resetPassword(): TestResponse
    {
        return $this->postJson('/auth/reset-password', [
            'email' => self::EMAIL,
            'token' => Password::createToken((new PasswordChangeTestUser)->forceFill(['email' => self::EMAIL])),
            'password' => 'New-Password-123',
            'password_confirmation' => 'New-Password-123',
        ]);
    }

    /**
     * Start a change to `new@example.com` and return the link mailed for it.
     */
    private function startPendingEmail(PasswordChangeTestUser $user): string
    {
        app(UpdatesUserProfiles::class)->update($user, ['email' => 'new@example.com']);
        $this->assertSame('new@example.com', $this->row($user)->pending_email);

        return (string) Notification::sent(new AnonymousNotifiable, PendingEmailNotification::class)->last()->link;
    }

    /**
     * Replay the link as the client's page does, from its query, or open it as it is.
     */
    private function open(string $link): TestResponse
    {
        Auth::forgetGuards();
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

        return isset($query['id'])
            ? $this->getJson("/email/verify/{$query['id']}/{$query['hash']}?" . http_build_query([
                'expires' => $query['expires'],
                'signature' => $query['signature'],
            ]))
            : $this->getJson($link);
    }

    /**
     * A device whose device code is its user code, not decided yet.
     */
    private function openDeviceCode(string $code): void
    {
        DeviceCode::query()->create([
            'user_code' => $code,
            'device_code_hash' => hash('sha256', $code),
            'interval' => 5,
            'expires_at' => now()->addMinutes(5),
        ]);
    }

    private function approveDevice(PasswordChangeTestUser $user, string $code): void
    {
        $this->openDeviceCode($code);
        $this->assertNull(app(ApprovesDeviceCodes::class)->approve($user, $code, true, null));
    }

    private function poll(string $code): TestResponse
    {
        return $this->postJson('/auth/device/token', ['device_code' => $code]);
    }

    private function assertSignedIn(string $token): void
    {
        $this->send($token, 'GET', '/auth/user')->assertOk();
    }

    private function assertSignedOut(string $token): void
    {
        $this->send($token, 'GET', '/auth/user')->assertUnauthorized();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function send(string $token, string $method, string $uri, array $input = []): TestResponse
    {
        Auth::forgetGuards();
        $response = $this->json($method, $uri, $input, ['Authorization' => "Bearer {$token}"]);
        Auth::forgetGuards();

        return $response;
    }
}

/**
 * The mass-assignment surface and the casts of `stubs/models/User.php`: none for the pending columns.
 *
 * @property string $name
 * @property string|null $password
 * @property \Illuminate\Support\Carbon|null $email_verified_at
 */
final class PasswordChangeTestUser extends Authenticatable implements MustVerifyEmail
{
    use ConditionallyUsesUuids;
    use HasApiTokens;
    use HasGuestSupport;
    use HasProfilePhoto;
    use HasSocialAccounts;
    use Notifiable;
    use TwoFactorAuthenticatable;
    use VerifiesEmail;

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

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_guest' => 'boolean',
        ];
    }
}
