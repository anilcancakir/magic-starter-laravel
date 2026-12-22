<?php

namespace AnilcanCakir\MagicStarter\Tests\Http\Controllers;

use AnilcanCakir\MagicStarter\Contracts\SendsEmailOtpCodes;
use AnilcanCakir\MagicStarter\Events\UnverifiedAccountClaimed;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Models\PushDevice;
use AnilcanCakir\MagicStarter\Models\SocialAccount;
use AnilcanCakir\MagicStarter\Support\TwoFactorAuthenticationProvider;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use AnilcanCakir\MagicStarter\Traits\HasNotifications;
use AnilcanCakir\MagicStarter\Traits\HasSocialAccounts;
use AnilcanCakir\MagicStarter\Traits\MustVerifyEmail as VerifiesEmail;
use AnilcanCakir\MagicStarter\Traits\TwoFactorAuthenticatable;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\SanctumServiceProvider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\SocialiteServiceProvider;
use Laravel\Socialite\Two\GoogleProvider;
use onesignal\client\api\DefaultApi;
use onesignal\client\model\PropertiesObject;
use onesignal\client\model\Subscription;
use onesignal\client\model\User as OneSignalUser;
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
            Features::emailOtp(),
            Features::notifications(),
            Features::onesignal(),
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
            $table->string('password')->nullable();
            $table->rememberToken();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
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

        foreach (['create_social_accounts_table', 'create_push_devices_table'] as $migration) {
            (require __DIR__ . "/../../../database/migrations/{$migration}.php")->up();
        }
    }

    protected function tearDown(): void
    {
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

    /**
     * A challenge names the account and not the factor it was issued for. The
     * registrant swaps the confirmed factor for a fresh one that was never
     * confirmed, which leaves the account claimable and the code computable.
     */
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
     * The SMS opt-out has to stay on record, so the OneSignal user is not
     * deleted with its push subscriptions.
     */
    public function test_the_claim_releases_the_push_devices_of_the_registrant(): void
    {
        $this->provisionOneSignal();
        $user = $this->makeUser();
        $this->reportPushDevice($user);
        $bystander = $this->makeUser(['email' => 'grace@example.com']);
        $this->reportPushDevice($bystander);
        $deleted = [];
        $client = $this->createMock(DefaultApi::class);
        $client->expects($this->once())
            ->method('getUser')
            ->with('app-xyz', 'external_id', 'user_' . $user->getKey())
            ->willReturn($this->oneSignalUser());
        $client->expects($this->never())->method('deleteUser');
        $client->method('deleteSubscription')->willReturnCallback(
            function (string $appId, string $id) use (&$deleted): void {
                $deleted[$id] = DB::transactionLevel();
            },
        );
        $this->app->instance(DefaultApi::class, $client);

        $this->claim();

        $this->assertSame([$bystander->getKey()], PushDevice::query()->pluck('user_id')->all());
        $this->assertSame(['sub-ios' => 0, 'sub-chrome' => 0], $deleted, 'The calls wait for the commit.');
    }

    public function test_a_onesignal_failure_is_reported_and_the_owner_is_signed_in(): void
    {
        $this->provisionOneSignal();
        $this->reportPushDevice($this->makeUser());
        $client = $this->createMock(DefaultApi::class);
        $client->method('getUser')->willThrowException(new RuntimeException('Connection refused.'));
        $this->app->instance(DefaultApi::class, $client);
        Exceptions::fake();

        $this->claim();

        Exceptions::assertReported(RuntimeException::class);
        $this->assertSame(0, PushDevice::query()->count());
    }

    public function test_a_claim_that_rolls_back_keeps_the_push_devices(): void
    {
        $this->provisionOneSignal();
        $this->reportPushDevice($this->makeUser());
        $client = $this->createMock(DefaultApi::class);
        $client->expects($this->never())->method('getUser');
        $this->app->instance(DefaultApi::class, $client);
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

    /**
     * Sign the owner in with an emailed code, which claims the account.
     */
    private function claim(): TestResponse
    {
        $response = $this->submitOwnersCode()->assertOk();

        $this->assertNotNull(ClaimEndsPendingSignInsUser::query()->firstWhere('email', self::EMAIL)->email_verified_at);

        return $response;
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
        $verifier = str_repeat('v', 43);

        $redirect = $this->get('/auth/social/google/redirect?' . http_build_query([
            'platform' => 'ios',
            'challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ]))->assertRedirect();
        $callback = $this->get('/magic-starter/social/google/callback?' . http_build_query([
            'code' => 'google-code',
            'state' => $this->locationQuery($redirect)['state'],
        ]))->assertRedirect();

        return [$this->locationQuery($callback)['code'], $verifier];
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

    private function provisionOneSignal(): void
    {
        config([
            'magic-starter.onesignal.app_id' => 'app-xyz',
            'magic-starter.onesignal.rest_api_key' => 'rest-key',
        ]);
    }

    private function oneSignalUser(): OneSignalUser
    {
        $subscriptions = [];

        foreach ([
            'sub-ios' => Subscription::TYPE_I_OS_PUSH,
            'sub-chrome' => Subscription::TYPE_CHROME_PUSH,
            'sub-sms' => Subscription::TYPE_SMS,
            'sub-email' => Subscription::TYPE_EMAIL,
        ] as $id => $type) {
            $subscriptions[] = (new Subscription)->setId($id)->setType($type)->setEnabled(true);
        }

        return (new OneSignalUser)
            ->setProperties(new PropertiesObject)
            ->setSubscriptions($subscriptions);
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

    protected $table = 'users';

    protected $guarded = [];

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
