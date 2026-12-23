<?php

namespace AnilcanCakir\MagicStarter\Tests\Http\Controllers;

use AnilcanCakir\MagicStarter\Actions\CacheOtpVerifier;
use AnilcanCakir\MagicStarter\Contracts\ApprovesDeviceCodes;
use AnilcanCakir\MagicStarter\Contracts\ConfirmsTwoFactorAuthentication;
use AnilcanCakir\MagicStarter\Contracts\ConnectsSocialAccounts;
use AnilcanCakir\MagicStarter\Contracts\DisablesTwoFactorAuthentication;
use AnilcanCakir\MagicStarter\Contracts\DisconnectsSocialAccounts;
use AnilcanCakir\MagicStarter\Contracts\EnablesTwoFactorAuthentication;
use AnilcanCakir\MagicStarter\Contracts\GeneratesNewRecoveryCodes;
use AnilcanCakir\MagicStarter\Contracts\ReleasesUserBilling;
use AnilcanCakir\MagicStarter\Contracts\ResolvesOtpUsers;
use AnilcanCakir\MagicStarter\Contracts\SchedulesUserDeletion;
use AnilcanCakir\MagicStarter\Contracts\SendsEmailOtpCodes;
use AnilcanCakir\MagicStarter\Contracts\SetsUserPasswords;
use AnilcanCakir\MagicStarter\Contracts\UpdatesUserPasswords;
use AnilcanCakir\MagicStarter\Contracts\UpdatesUserProfiles;
use AnilcanCakir\MagicStarter\Events\UnverifiedAccountClaimed;
use AnilcanCakir\MagicStarter\Events\UserDeletionCancelled;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Models\DeviceCode;
use AnilcanCakir\MagicStarter\Models\PushDevice;
use AnilcanCakir\MagicStarter\Models\SocialAccount;
use AnilcanCakir\MagicStarter\Social\IdTokenVerifier;
use AnilcanCakir\MagicStarter\Social\VerifiedIdentity;
use AnilcanCakir\MagicStarter\Support\SignInStamp;
use AnilcanCakir\MagicStarter\Support\TwoFactorAuthenticationProvider;
use AnilcanCakir\MagicStarter\Support\TwoFactorChallengeToken;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use AnilcanCakir\MagicStarter\Traits\HasNotifications;
use AnilcanCakir\MagicStarter\Traits\HasSocialAccounts;
use AnilcanCakir\MagicStarter\Traits\MustVerifyEmail as VerifiesEmail;
use AnilcanCakir\MagicStarter\Traits\TwoFactorAuthenticatable;
use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\SanctumServiceProvider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\SocialiteServiceProvider;
use Laravel\Socialite\Two\GoogleProvider;
use onesignal\client\api\DefaultApi;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * What the first registrant of an unverified account had started before the
 * mailbox owner claimed it, finished after the claim.
 *
 * Every test walks the real sequence over HTTP: the registrant starts a
 * sign-in, the owner signs in with an emailed code, and the registrant tries
 * to finish. The claim itself is {@see OtpSignInTest}'s.
 */
final class ClaimEndsPendingSignInsTest extends TestCase
{
    private const EMAIL = 'ada@example.com';

    private const PASSWORD = 'Old-Password-123';

    /**
     * The code last mailed to the owner.
     */
    private ClaimEndsPendingSignInsOutbox $outbox;

    /**
     * @param  \Illuminate\Foundation\Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            SanctumServiceProvider::class,
            SocialiteServiceProvider::class,
            MagicStarterServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $app['config']->set('auth.providers.users.model', ClaimEndsPendingSignInsUser::class);
        $app['config']->set('magic-starter.models.user', ClaimEndsPendingSignInsUser::class);
        $app['config']->set('magic-starter.features', [
            Features::deviceCode(),
            Features::emailOtp(),
            Features::extendedProfile(),
            Features::notifications(),
            Features::onesignal(),
            Features::phoneOtp(),
            Features::signInHandoff(),
            Features::socialLogin(),
            Features::twoFactorAuthentication(),
        ]);
        $app['config']->set('magic-starter.social.providers', ['google']);
        $app['config']->set('magic-starter.social.redirects.ios', 'myapp://auth/social');
        $app['config']->set('services.google.client_id', 'google-client');
    }

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::useUserModel(ClaimEndsPendingSignInsUser::class);

        $this->outbox = new ClaimEndsPendingSignInsOutbox;
        $this->app->instance(SendsEmailOtpCodes::class, $this->outbox);

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique()->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('phone')->nullable();
            $table->string('locale')->nullable();
            $table->string('timezone')->nullable();
            $table->string('password')->nullable();
            $table->rememberToken();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->timestamp('deletion_scheduled_at')->nullable();
            $table->timestamp('orphaned_at')->nullable();
            $table->boolean('is_guest')->default(false);
            $table->timestamps();
        });

        Schema::create('personal_access_tokens', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuidMorphs('tokenable');
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();
        });

        Schema::create('password_reset_tokens', function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        $migrations = [
            'create_social_accounts_table',
            'create_push_devices_table',
            'create_device_codes_table',
        ];

        foreach ($migrations as $migration) {
            (require __DIR__ . "/../../../database/migrations/{$migration}.php")->up();
        }
    }

    protected function tearDown(): void
    {
        ClaimEndsPendingSignInsUser::$tokenColumn = 'remember_token';
        Model::preventAccessingMissingAttributes(false);
        MagicStarter::reset();
        parent::tearDown();
    }

    public function test_a_handoff_code_minted_before_the_claim_answers_like_an_expired_one(): void
    {
        $bearer = $this->bearer($this->makeUser());
        $code = $this->postJson('/auth/handoff', [], $bearer)->assertCreated()->json('data.code');

        $this->claim();
        $refused = $this->exchangeHandoff($code);

        $refused->assertUnprocessable()->assertJsonPath('code', 'handoff_expired');
        $this->assertSame($this->exchangeHandoff(str_repeat('x', 64))->json(), $refused->json());
        $this->assertOnlyTheOwnerIsSignedIn();
    }

    public function test_the_owner_hands_off_the_claimed_account(): void
    {
        $this->makeUser();
        $bearer = ['Authorization' => 'Bearer ' . $this->claim()->json('data.token')];

        $code = $this->postJson('/auth/handoff', [], $bearer)->assertCreated()->json('data.code');

        $this->exchangeHandoff($code)->assertOk()->assertJsonPath('data.user.email', self::EMAIL);
    }

    /**
     * Neither a sign-out nor a password change rotates what a pending code is held to.
     */
    public function test_a_handoff_survives_a_password_change_and_a_sign_out(): void
    {
        $bearer = $this->bearer($this->makeUser());
        $code = $this->postJson('/auth/handoff', [], $bearer)->assertCreated()->json('data.code');

        $this->putJson('/user/password', [
            'current_password' => self::PASSWORD,
            'password' => 'New-Password-123',
            'password_confirmation' => 'New-Password-123',
        ], $bearer)->assertOk();
        $this->postJson('/auth/logout', [], $bearer)->assertOk();

        $this->exchangeHandoff($code)->assertOk();
    }

    public function test_a_social_code_minted_before_the_claim_answers_like_an_expired_one(): void
    {
        [$code, $verifier] = $this->startSocialSignIn();
        $this->assertFalse(SocialAccount::query()->sole()->owner_confirmed);

        $this->claim();
        $refused = $this->exchangeSocial($code, $verifier);

        $refused->assertUnprocessable()->assertJsonPath('code', 'flow_expired');
        $this->assertSame($this->exchangeSocial(str_repeat('x', 64), $verifier)->json(), $refused->json());
        $this->assertOnlyTheOwnerIsSignedIn();
    }

    public function test_a_social_code_signs_in_while_nobody_claimed_the_account(): void
    {
        [$code, $verifier] = $this->startSocialSignIn();

        $this->exchangeSocial($code, $verifier)->assertOk()->assertJsonPath('data.user.email', self::EMAIL);
    }

    public function test_a_two_factor_challenge_issued_before_the_claim_is_refused(): void
    {
        $user = $this->makeUser([
            'two_factor_secret' => encrypt('ORUGS4ZANFZSAYJA'),
            'two_factor_confirmed_at' => now(),
        ]);
        $bearer = $this->bearer($user);
        $challenge = $this->postJson('/auth/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])
            ->assertOk()
            ->json('two_factor_token');
        $password = ['password' => self::PASSWORD];
        $this->deleteJson('/two-factor-authentication', $password, $bearer)->assertOk();
        $secret = $this->postJson('/two-factor-authentication', $password, $bearer)->assertOk()->json('data.secret');

        $this->claim();

        $this->signedOut()->postJson('/auth/two-factor-challenge', [
            'two_factor_token' => $challenge,
            'code' => app(TwoFactorAuthenticationProvider::class)->engine->getCurrentOtp($secret),
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'two_factor_token' => 'Two-factor authentication token has expired.',
        ]);
        $this->assertOnlyTheOwnerIsSignedIn();
    }

    /**
     * A subscription deleted at OneSignal may not come back on the owner's own phone.
     */
    public function test_the_claim_deletes_the_push_device_rows_and_leaves_onesignal_alone(): void
    {
        config([
            'magic-starter.onesignal.app_id' => 'app-xyz',
            'magic-starter.onesignal.rest_api_key' => 'rest-key',
        ]);
        $client = $this->createMock(DefaultApi::class);
        $client->expects($this->never())->method($this->anything());
        $this->app->instance(DefaultApi::class, $client);
        $this->reportPushDevice($this->makeUser());
        $bystander = $this->makeUser(['email' => 'grace@example.com']);
        $this->reportPushDevice($bystander);

        $this->claim();

        $this->assertSame([$bystander->getKey()], PushDevice::query()->pluck('user_id')->all());
    }

    public function test_a_claim_that_rolls_back_keeps_the_push_devices(): void
    {
        $this->reportPushDevice($this->makeUser());
        Event::listen(UnverifiedAccountClaimed::class, function (): void {
            throw new RuntimeException('The listener failed.');
        });

        $this->submitOwnersCode()->assertInternalServerError();

        $this->assertSame(1, PushDevice::query()->count());
    }

    public function test_a_claim_works_without_the_push_devices_table(): void
    {
        Schema::drop('push_devices');
        $this->makeUser();

        $this->claim();
    }

    public function test_a_password_reset_ends_a_pending_handoff(): void
    {
        $user = $this->makeUser();
        $code = $this->postJson('/auth/handoff', [], $this->bearer($user))->assertCreated()->json('data.code');

        $this->resetPassword($user)->assertOk();

        $this->exchangeHandoff($code)->assertUnprocessable()->assertJsonPath('code', 'handoff_expired');
    }

    /**
     * No provider link is involved: every reset ends every session.
     */
    public function test_a_password_reset_signs_every_device_out(): void
    {
        $user = $this->makeUser();
        $bearer = $this->bearer($user);
        $bystander = $this->bearer($this->makeUser(['email' => 'grace@example.com']));
        $this->getJson('/auth/user', $bearer)->assertOk();
        $resets = 0;
        Event::listen(PasswordReset::class, function () use (&$resets): void {
            $resets++;
        });

        $this->resetPassword($user)->assertOk()->assertExactJson([
            'data' => null,
            'message' => __('passwords.reset'),
        ]);

        $this->assertSame(1, $resets);
        $this->signedOut()->getJson('/auth/user', $bearer)->assertUnauthorized();
        $this->signedOut()->getJson('/auth/user', $bystander)->assertOk();
    }

    public function test_a_password_reset_ends_an_approved_device_code(): void
    {
        $user = $this->makeUser();
        $bystander = $this->makeUser(['email' => 'grace@example.com']);
        $this->approveDevice($user, 'BCDFGHJK');
        $this->approveDevice($bystander, 'LMNPQRST');

        $this->resetPassword($user)->assertOk();

        $this->postJson('/auth/device/token', ['device_code' => 'BCDFGHJK'])
            ->assertBadRequest()
            ->assertJsonPath('error', 'expired_token');
        $this->assertNobodyIsSignedIn();
        $this->postJson('/auth/device/token', ['device_code' => 'LMNPQRST'])->assertOk();
    }

    public function test_a_deletion_the_claim_already_ended_cancels_no_subscription(): void
    {
        config(['magic-starter.account_deletion.billing' => 'release']);
        $billing = $this->createMock(ReleasesUserBilling::class);
        $billing->expects($this->never())->method('release');
        $this->app->instance(ReleasesUserBilling::class, $billing);
        $loaded = ClaimEndsPendingSignInsUser::query()->findOrFail($this->makeUser()->getKey());
        $this->claim();

        $this->expectException(AuthenticationException::class);

        app(SchedulesUserDeletion::class)->schedule($loaded);
    }

    public function test_a_challenge_without_a_stamp_is_refused(): void
    {
        $user = $this->makeUser([
            'two_factor_secret' => encrypt('ORUGS4ZANFZSAYJA'),
            'two_factor_recovery_codes' => encrypt(json_encode(['first-code', 'second-code'])),
            'two_factor_confirmed_at' => now(),
        ]);
        $challenge = Crypt::encryptString((string) json_encode([
            'user_id' => $user->getKey(),
            'expires_at' => now()->addMinutes(5)->timestamp,
        ]));

        $this->postJson('/auth/two-factor-challenge', [
            'two_factor_token' => $challenge,
            'recovery_code' => 'first-code',
        ])->assertUnprocessable()->assertJsonValidationErrors(['two_factor_token']);
    }

    /**
     * An empty remember token name is Laravel's way of saying the model has none.
     */
    public function test_a_model_without_a_remember_token_hands_off_in_strict_mode(): void
    {
        Schema::dropColumns('users', ['remember_token']);
        ClaimEndsPendingSignInsUser::$tokenColumn = '';
        Model::preventAccessingMissingAttributes();

        $user = $this->makeUser();
        $code = $this->postJson('/auth/handoff', [], $this->bearer($user))->assertCreated()->json('data.code');
        $this->assertTrue(SignInStamp::guard($user->fresh(), fn (): bool => true));

        // The answer reads columns this table leaves out, which is another matter.
        Model::preventAccessingMissingAttributes(false);
        $this->exchangeHandoff($code)->assertOk();
    }

    /**
     * @return array<string, array{Closure(ClaimEndsPendingSignInsUser): mixed}>
     */
    public static function writers(): array
    {
        $password = [
            'current_password' => self::PASSWORD,
            'password' => 'New-Password-123',
            'password_confirmation' => 'New-Password-123',
        ];
        $identity = new VerifiedIdentity('google', 'google-sub-1', self::EMAIL, false);

        return [
            'password change' => [
                fn ($user) => app(UpdatesUserPasswords::class)->update($user, $password),
            ],
            'first password' => [
                fn ($user) => app(SetsUserPasswords::class)->set($user, $password),
            ],
            'email change' => [
                fn ($user) => app(UpdatesUserProfiles::class)->update($user, ['email' => 'eve@example.com']),
            ],
            'phone change' => [
                fn ($user) => app(UpdatesUserProfiles::class)->update($user, ['phone' => '+905550000009']),
            ],
            'provider link' => [
                fn ($user) => app(ConnectsSocialAccounts::class)->connect($user, $identity),
            ],
            'provider unlink' => [
                fn ($user) => app(DisconnectsSocialAccounts::class)->disconnect($user, 'github'),
            ],
            'device approval' => [
                fn ($user) => app(ApprovesDeviceCodes::class)->approve($user, 'BCDFGHJK', true, null),
            ],
            'device denial' => [
                fn ($user) => app(ApprovesDeviceCodes::class)->deny($user, 'BCDFGHJK'),
            ],
            'two-factor enrolment' => [
                fn ($user) => app(EnablesTwoFactorAuthentication::class)->enable($user),
            ],
            'two-factor confirmation' => [
                fn ($user) => app(ConfirmsTwoFactorAuthentication::class)->confirm(
                    $user,
                    app(TwoFactorAuthenticationProvider::class)->engine->getCurrentOtp($user->twoFactorSecret()),
                ),
            ],
            'two-factor removal' => [
                fn ($user) => app(DisablesTwoFactorAuthentication::class)->disable($user),
            ],
            'recovery codes' => [
                fn ($user) => app(GeneratesNewRecoveryCodes::class)->generate($user),
            ],
            'account deletion' => [
                fn ($user) => app(SchedulesUserDeletion::class)->schedule($user, immediately: true),
            ],
        ];
    }

    /**
     * @param  Closure(ClaimEndsPendingSignInsUser): mixed  $write
     */
    #[DataProvider('writers')]
    public function test_a_write_that_was_running_at_the_claim_changes_nothing(Closure $write): void
    {
        $loaded = ClaimEndsPendingSignInsUser::query()->findOrFail($this->makeUser([
            'two_factor_secret' => encrypt('ORUGS4ZANFZSAYJA'),
        ])->getKey());
        $this->claim();
        $this->linkAccount($loaded, 'github', confirmed: true);
        $this->linkAccount($loaded, 'apple', confirmed: true);
        DeviceCode::query()->create([
            'user_code' => 'BCDFGHJK',
            'device_code_hash' => hash('sha256', 'device'),
            'interval' => 5,
            'expires_at' => now()->addMinutes(5),
        ]);
        $before = $this->rows();

        try {
            $write($loaded);
            $this->fail('The write was not refused.');
        } catch (AuthenticationException) {
            $this->assertSame($before, $this->rows());
        }
    }

    public function test_a_password_change_running_at_the_claim_answers_401(): void
    {
        $bearer = $this->bearer($this->makeUser());
        $this->claimOnceLoaded(ClaimEndsPendingSignInsUser::class);

        $this->putJson('/user/password', [
            'current_password' => self::PASSWORD,
            'password' => 'New-Password-123',
            'password_confirmation' => 'New-Password-123',
        ], $bearer)->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);

        $this->assertNull(ClaimEndsPendingSignInsUser::query()->sole()->password);
    }

    public function test_a_push_report_running_at_the_claim_leaves_no_device(): void
    {
        $user = $this->makeUser();
        $bearer = $this->bearer($user);
        $this->claimOnceLoaded(ClaimEndsPendingSignInsUser::class);

        $this->postJson('/devices/push-state', [
            'external_id' => 'user_' . $user->getKey(),
            'subscription_id' => 'sub-1',
            'reachability' => PushDevice::REACHABLE,
            'captured_at' => now()->toIso8601String(),
        ], $bearer)->assertUnauthorized();

        $this->assertSame(0, PushDevice::query()->count());
    }

    public function test_a_password_reset_running_at_the_claim_answers_like_a_spent_link(): void
    {
        $user = $this->makeUser();

        // The token check loads the account first, then the broker.
        $this->claimOnceLoaded(ClaimEndsPendingSignInsUser::class, loads: 2);
        $refused = $this->resetPassword($user)->assertUnprocessable();

        $this->assertSame(__('passwords.token'), $refused->json('message'));
        $this->assertNull(ClaimEndsPendingSignInsUser::query()->sole()->password);
    }

    public function test_a_password_sign_in_running_at_the_claim_answers_like_a_wrong_password(): void
    {
        $this->makeUser();
        $this->claimOnceLoaded(ClaimEndsPendingSignInsUser::class);
        $input = ['email' => self::EMAIL, 'password' => self::PASSWORD];

        $refused = $this->postJson('/auth/login', $input)->assertUnauthorized();

        $this->assertSame($this->postJson('/auth/login', $input)->json(), $refused->json());
        $this->assertNobodyIsSignedIn();
    }

    public function test_a_sign_in_running_at_the_claim_does_not_write_the_old_password_back(): void
    {
        $this->makeUser(['password' => Hash::make(self::PASSWORD, ['rounds' => 5])]);
        $this->claimOnceLoaded(ClaimEndsPendingSignInsUser::class);

        $this->postJson('/auth/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertUnauthorized();

        $this->assertNull(ClaimEndsPendingSignInsUser::query()->sole()->password);
    }

    public function test_a_handoff_exchange_running_at_the_claim_answers_like_an_expired_code(): void
    {
        $bearer = $this->bearer($this->makeUser());
        $code = $this->postJson('/auth/handoff', [], $bearer)->assertCreated()->json('data.code');
        $this->claimOnceLoaded(ClaimEndsPendingSignInsUser::class);

        $this->exchangeHandoff($code)->assertUnprocessable()->assertJsonPath('code', 'handoff_expired');

        $this->assertNobodyIsSignedIn();
    }

    public function test_a_social_exchange_running_at_the_claim_answers_like_an_expired_code(): void
    {
        [$code, $verifier] = $this->startSocialSignIn();
        $this->claimOnceLoaded(ClaimEndsPendingSignInsUser::class);

        $this->exchangeSocial($code, $verifier)->assertUnprocessable()->assertJsonPath('code', 'flow_expired');

        $this->assertNobodyIsSignedIn();
    }

    public function test_a_phone_code_sign_in_running_at_the_claim_answers_like_a_wrong_code(): void
    {
        $this->makeUser(['phone' => '+905550000001']);
        Cache::put(CacheOtpVerifier::key('+905550000001'), '123456', 300);
        $this->claimOnceLoaded(ClaimEndsPendingSignInsUser::class);

        $this->postJson('/auth/otp/verify', ['phone' => '+905550000001', 'code' => '123456'])
            ->assertUnauthorized()
            ->assertExactJson(['message' => __('magic-starter::auth.otp.invalid')]);

        $this->assertNobodyIsSignedIn();
    }

    public function test_a_two_factor_challenge_running_at_the_claim_answers_like_an_expired_one(): void
    {
        $secret = 'ORUGS4ZANFZSAYJA';
        $user = $this->makeUser(['two_factor_secret' => encrypt($secret)]);
        $challenge = TwoFactorChallengeToken::issue([
            'user_id' => $user->getKey(),
            'expires_at' => now()->addMinutes(5)->timestamp,
            'stamp' => SignInStamp::of($user),
        ]);
        // The limiter loads the account first; the claim lands once the controller has.
        $this->claimOnceLoaded(ClaimEndsPendingSignInsUser::class, loads: 2);

        $this->postJson('/auth/two-factor-challenge', [
            'two_factor_token' => $challenge,
            'code' => app(TwoFactorAuthenticationProvider::class)->engine->getCurrentOtp($secret),
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'two_factor_token' => 'Two-factor authentication token has expired.',
        ]);

        $this->assertNobodyIsSignedIn();
    }

    public function test_a_registration_running_at_the_claim_signs_nobody_in(): void
    {
        Event::listen(Registered::class, fn () => $this->claimNow());

        $this->postJson('/auth/register', [
            'name' => 'Ada',
            'email' => self::EMAIL,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertUnauthorized();

        $this->assertNobodyIsSignedIn();
    }

    /**
     * @return array<string, array{class-string<Model>, int}>
     */
    public static function socialReads(): array
    {
        return [
            'the user was loaded' => [ClaimEndsPendingSignInsUser::class, 401],
            'the link was loaded' => [SocialAccount::class, 409],
        ];
    }

    /**
     * @param  class-string<Model>  $loaded
     */
    #[DataProvider('socialReads')]
    public function test_a_native_social_sign_in_running_at_the_claim_signs_nobody_in(string $loaded, int $status): void
    {
        $this->linkAccount($this->makeUser(), 'google', confirmed: false);
        $verifier = $this->createMock(IdTokenVerifier::class);
        $verifier->method('google')->willReturn(new VerifiedIdentity('google', 'google-sub-1', self::EMAIL, false));
        $this->app->instance(IdTokenVerifier::class, $verifier);
        $this->claimOnceLoaded($loaded);

        $this->postJson('/auth/social/google/token', ['id_token' => 'signed'])->assertStatus($status);

        $this->assertNobodyIsSignedIn();
        $this->assertSame(0, SocialAccount::query()->count());
    }

    public function test_a_browser_social_sign_in_running_at_the_claim_returns_an_expired_flow(): void
    {
        $this->linkAccount($this->makeUser(), 'google', confirmed: false);
        $this->claimOnceLoaded(ClaimEndsPendingSignInsUser::class);

        $callback = $this->finishSocialRedirect(str_repeat('v', 43));

        $this->assertSame(['error' => 'flow_expired'], $this->locationQuery($callback));
        $this->assertSame(0, SocialAccount::query()->count());
    }

    /**
     * A claim locks the user and then its device codes; the other order could deadlock with it.
     */
    public function test_a_device_code_is_locked_after_its_user(): void
    {
        $user = $this->makeUser();
        DeviceCode::query()->create([
            'user_code' => 'BCDFGHJK',
            'device_code_hash' => hash('sha256', 'device'),
            'interval' => 5,
            'expires_at' => now()->addMinutes(5),
        ]);

        $approval = $this->lockOrder(
            fn () => $this->assertNull(app(ApprovesDeviceCodes::class)->approve($user, 'BCDFGHJK', true, null)),
        );
        $poll = $this->lockOrder(
            fn () => $this->postJson('/auth/device/token', ['device_code' => 'device'])->assertOk(),
        );

        $this->assertSame(['users', 'device_codes'], $approval);
        $this->assertSame(['users', 'device_codes'], $poll);
    }

    /**
     * A host that pauses work on a scheduled deletion resumes it over the network.
     */
    public function test_a_sign_in_announces_the_cancelled_deletion_after_its_commit(): void
    {
        $this->makeUser(['deletion_scheduled_at' => now()]);
        $levels = [];
        Event::listen(UserDeletionCancelled::class, function () use (&$levels): void {
            $levels[] = DB::transactionLevel();
        });

        $this->postJson('/auth/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonPath('data.deletion_cancelled', true);

        $this->assertSame([0], $levels);
    }

    /**
     * A notice that schedules the deletion after the request read the account must not outlive the sign-in.
     *
     * @param  Closure(self): TestResponse  $signIn
     */
    #[DataProvider('signIns')]
    public function test_a_deletion_scheduled_while_a_sign_in_runs_is_cancelled_by_it(Closure $signIn): void
    {
        Event::fake([UserDeletionCancelled::class]);

        $response = $signIn($this)->assertSuccessful()->assertJsonPath('data.deletion_cancelled', true);

        $user = DB::table('users')->sole();
        $this->assertNull($user->deletion_scheduled_at);
        $this->assertNull($user->orphaned_at);
        $this->assertNull($response->json('data.user.deletion_scheduled_at'));
        Event::assertDispatchedTimes(UserDeletionCancelled::class, 1);
    }

    /**
     * @return array<string, array{Closure(self): TestResponse}>
     */
    public static function signIns(): array
    {
        return [
            'a password' => [function (self $test): TestResponse {
                $test->makeUser();
                $test->scheduleOnceLoaded();

                return $test->postJson('/auth/login', ['email' => self::EMAIL, 'password' => self::PASSWORD]);
            }],
            'a second factor' => [function (self $test): TestResponse {
                $secret = 'ORUGS4ZANFZSAYJA';
                $user = $test->makeUser(['two_factor_secret' => encrypt($secret)]);
                $challenge = TwoFactorChallengeToken::issue([
                    'user_id' => $user->getKey(),
                    'expires_at' => now()->addMinutes(5)->timestamp,
                    'stamp' => SignInStamp::of($user),
                ]);
                // The limiter loads the account first, then the controller.
                $test->scheduleOnceLoaded(loads: 2);

                return $test->postJson('/auth/two-factor-challenge', [
                    'two_factor_token' => $challenge,
                    'code' => app(TwoFactorAuthenticationProvider::class)->engine->getCurrentOtp($secret),
                ]);
            }],
            'a registration' => [function (self $test): TestResponse {
                Event::listen(Registered::class, fn () => $test->scheduleNow());

                return $test->postJson('/auth/register', [
                    'name' => 'Ada',
                    'email' => self::EMAIL,
                    'password' => self::PASSWORD,
                    'password_confirmation' => self::PASSWORD,
                ]);
            }],
        ];
    }

    public function test_a_sign_in_announces_no_cancellation_another_one_made_while_it_ran(): void
    {
        $this->makeUser(['deletion_scheduled_at' => now()]);
        Event::fake([UserDeletionCancelled::class]);
        $loads = 1;
        ClaimEndsPendingSignInsUser::retrieved(function () use (&$loads): void {
            if (--$loads === 0) {
                DB::table('users')->update(['deletion_scheduled_at' => null]);
            }
        });

        $this->postJson('/auth/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonMissingPath('data.deletion_cancelled');

        Event::assertNotDispatched(UserDeletionCancelled::class);
    }

    private function scheduleOnceLoaded(int $loads = 1): void
    {
        ClaimEndsPendingSignInsUser::retrieved(function () use (&$loads): void {
            if (--$loads === 0) {
                $this->scheduleNow();
            }
        });
    }

    /**
     * Schedule the account as an orphan the way another request would, while this one goes on.
     */
    private function scheduleNow(): void
    {
        DB::table('users')->update(['deletion_scheduled_at' => now(), 'orphaned_at' => now()]);
    }

    /**
     * Sign the owner in with an emailed code, which claims the account.
     */
    private function claim(): TestResponse
    {
        $response = $this->submitOwnersCode()->assertOk();

        $this->assertNotNull(ClaimEndsPendingSignInsUser::query()->firstWhere('email', self::EMAIL)->email_verified_at);

        return $response;
    }

    /**
     * Claim the account the way another request would, while this one goes on.
     */
    private function claimNow(): void
    {
        $user = app(ResolvesOtpUsers::class)->resolve('email', self::EMAIL, null, request());

        $this->assertNotNull($user?->email_verified_at);
    }

    /**
     * Claim the account right after the next row of the model is read.
     *
     * @param  class-string<Model>  $model
     */
    private function claimOnceLoaded(string $model, int $loads = 1): void
    {
        $model::retrieved(function () use (&$loads): void {
            if (--$loads === 0) {
                $this->claimNow();
            }
        });
    }

    private function resetPassword(ClaimEndsPendingSignInsUser $user): TestResponse
    {
        return $this->signedOut()->postJson('/auth/reset-password', [
            'email' => self::EMAIL,
            'token' => Password::createToken($user),
            'password' => 'New-Password-123',
            'password_confirmation' => 'New-Password-123',
        ]);
    }

    /**
     * An approved device whose device code is its user code, not polled yet.
     */
    private function approveDevice(ClaimEndsPendingSignInsUser $user, string $code): void
    {
        DeviceCode::query()->create([
            'user_code' => $code,
            'device_code_hash' => hash('sha256', $code),
            'interval' => 5,
            'expires_at' => now()->addMinutes(5),
        ]);

        $this->assertNull(app(ApprovesDeviceCodes::class)->approve($user, $code, true, null));
    }

    private function linkAccount(ClaimEndsPendingSignInsUser $user, string $provider, bool $confirmed): void
    {
        SocialAccount::query()->create([
            'user_id' => $user->getKey(),
            'provider' => $provider,
            'provider_user_id' => $provider . '-sub-1',
            'owner_confirmed' => $confirmed,
        ]);
    }

    /**
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function rows(): array
    {
        $rows = [];

        foreach (['users', 'social_accounts', 'device_codes', 'personal_access_tokens'] as $table) {
            $rows[$table] = DB::table($table)->get()->map(fn (object $row): array => (array) $row)->all();
        }

        return $rows;
    }

    private function submitOwnersCode(): TestResponse
    {
        $this->signedOut()->postJson('/auth/otp/send', ['email' => self::EMAIL])->assertOk();

        return $this->postJson('/auth/otp/verify', ['email' => self::EMAIL, 'code' => $this->outbox->code]);
    }

    private function exchangeHandoff(string $code): TestResponse
    {
        return $this->signedOut()->postJson('/auth/handoff/exchange', ['code' => $code]);
    }

    private function exchangeSocial(string $code, string $verifier): TestResponse
    {
        return $this->signedOut()->postJson('/auth/social/exchange', [
            'code' => $code,
            'code_verifier' => $verifier,
        ]);
    }

    /**
     * Sign up through a Google identity whose address Google does not vouch
     * for, up to the one-time code the app would exchange.
     *
     * @return array{string, string} the code and its verifier
     */
    private function startSocialSignIn(): array
    {
        $verifier = str_repeat('v', 43);

        return [$this->locationQuery($this->finishSocialRedirect($verifier))['code'], $verifier];
    }

    /**
     * Walk the browser flow up to the callback's redirect into the app.
     */
    private function finishSocialRedirect(string $verifier): TestResponse
    {
        $mock = new MockHandler([
            new Response(200, [], (string) json_encode(['access_token' => 'google-access', 'token_type' => 'Bearer'])),
            new Response(200, [], (string) json_encode([
                'sub' => 'google-sub-1',
                'email' => self::EMAIL,
                'email_verified' => false,
                'name' => 'Ada',
            ])),
        ]);
        Socialite::extend('google', fn ($app) => (new GoogleProvider(
            $app['request'],
            'google-client',
            'google-secret',
            '',
        ))->setHttpClient(new Client(['handler' => HandlerStack::create($mock)])));

        $redirect = $this->get('/auth/social/google/redirect?' . http_build_query([
            'platform' => 'ios',
            'challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ]))->assertRedirect();

        return $this->get('/magic-starter/social/google/callback?' . http_build_query([
            'code' => 'google-code',
            'state' => $this->locationQuery($redirect)['state'],
        ]))->assertRedirect();
    }

    /**
     * @return array<string, string>
     */
    private function locationQuery(TestResponse $response): array
    {
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

        return $query;
    }

    private function reportPushDevice(ClaimEndsPendingSignInsUser $user): void
    {
        $this->signedOut()->postJson('/devices/push-state', [
            'external_id' => 'user_' . $user->getKey(),
            'subscription_id' => 'sub-of-' . $user->getKey(),
            'reachability' => PushDevice::REACHABLE,
            'captured_at' => now()->toIso8601String(),
        ], $this->bearer($user))->assertNoContent();
    }

    /**
     * The order in which the tables a claim locks are first read inside a transaction.
     *
     * @return list<string>
     */
    private function lockOrder(Closure $work): array
    {
        $tables = [];

        DB::listen(function (QueryExecuted $query) use (&$tables): void {
            if (DB::transactionLevel() > 0 && preg_match('/^select .* from "(users|device_codes)"/', $query->sql, $match)) {
                $tables[] = $match[1];
            }
        });
        $work();

        return array_values(array_unique($tables));
    }

    private function assertNobodyIsSignedIn(): void
    {
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
    }

    private function assertOnlyTheOwnerIsSignedIn(): void
    {
        $this->assertSame(1, DB::table('personal_access_tokens')->count());
    }

    /**
     * Forget the user a guard resolved, so the next request stands on its own bearer.
     */
    private function signedOut(): static
    {
        $this->app['auth']->forgetGuards();

        return $this;
    }

    /**
     * @return array<string, string>
     */
    private function bearer(ClaimEndsPendingSignInsUser $user): array
    {
        return ['Authorization' => 'Bearer ' . $user->createToken('registrant')->plainTextToken];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeUser(array $attributes = []): ClaimEndsPendingSignInsUser
    {
        return ClaimEndsPendingSignInsUser::query()->forceCreate([
            'name' => 'Ada',
            'email' => self::EMAIL,
            'password' => Hash::make(self::PASSWORD),
            ...$attributes,
        ]);
    }
}

final class ClaimEndsPendingSignInsOutbox implements SendsEmailOtpCodes
{
    public string $code = '';

    public function send(string $email, string $code): void
    {
        $this->code = $code;
    }
}

/**
 * @property string $id
 * @property \Illuminate\Support\Carbon|null $email_verified_at
 */
final class ClaimEndsPendingSignInsUser extends Authenticatable implements MustVerifyEmail
{
    use HasApiTokens;
    use HasNotifications;
    use HasSocialAccounts;
    use HasUuids;
    use TwoFactorAuthenticatable;
    use VerifiesEmail;

    public static string $tokenColumn = 'remember_token';

    protected $table = 'users';

    protected $guarded = [];

    public function getRememberTokenName(): string
    {
        return self::$tokenColumn;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }
}
