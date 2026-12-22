<?php

namespace AnilcanCakir\MagicStarter\Tests\Http\Controllers;

use AnilcanCakir\MagicStarter\Http\Controllers\TwoFactorChallengeController;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Support\SignInStamp;
use AnilcanCakir\MagicStarter\Support\TwoFactorAuthenticationProvider;
use AnilcanCakir\MagicStarter\Support\TwoFactorChallengeToken;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Auth\Authenticatable as AuthenticatableTrait;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\Access\Authorizable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

final class TwoFactorChallengeControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::reset();

        config([
            'app.key' => 'base64:XG8o1YFkL9FzM3NqZ8eB4Q6dC9yQ/K1R+g3M5T3r8P4=',
            'database.default' => 'testing',
            'database.connections.testing' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
            'magic-starter.models.user' => TwoFactorChallengeControllerTestUser::class,
        ]);

        Schema::create('users', function ($table): void {
            $table->uuid('id')->primary();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->rememberToken();
            $table->boolean('is_guest')->default(false);
            $table->string('device_id')->unique()->nullable();
            $table->string('phone')->nullable()->unique();
            $table->char('phone_country', 2)->nullable();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->string('locale')->nullable();
            $table->string('timezone')->nullable();
            $table->string('current_team_id')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamps();
        });

        Route::post('/auth/two-factor-challenge', [TwoFactorChallengeController::class, 'store']);
    }

    public function test_challenge_with_valid_totp_code_returns_user_and_token(): void
    {
        /** @var TwoFactorAuthenticationProvider $provider */
        $provider = app(TwoFactorAuthenticationProvider::class);
        $secret = $provider->engine->generateSecretKey();

        $user = TwoFactorChallengeControllerTestUser::query()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
            'two_factor_secret' => encrypt($secret),
            'two_factor_confirmed_at' => now(),
        ]);

        $challengeToken = $this->challengeFor($user);

        $code = $provider->engine->getCurrentOtp($secret);

        $this->postJson('/auth/two-factor-challenge', [
            'two_factor_token' => $challengeToken,
            'code' => $code,
        ])
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'user',
                    'token',
                ],
                'message',
            ]);
    }

    public function test_a_code_that_signed_in_once_is_refused_the_second_time(): void
    {
        /** @var TwoFactorAuthenticationProvider $provider */
        $provider = app(TwoFactorAuthenticationProvider::class);
        $secret = $provider->engine->generateSecretKey();

        $user = TwoFactorChallengeControllerTestUser::query()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
            'two_factor_secret' => encrypt($secret),
            'two_factor_confirmed_at' => now(),
        ]);

        $payload = [
            'two_factor_token' => $this->challengeFor($user),
            'code' => $provider->engine->getCurrentOtp($secret),
        ];

        $this->postJson('/auth/two-factor-challenge', $payload)->assertOk();

        $this->postJson('/auth/two-factor-challenge', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);
    }

    public function test_challenge_with_valid_recovery_code_returns_user_and_token(): void
    {
        $user = TwoFactorChallengeControllerTestUser::query()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
            'two_factor_secret' => encrypt('ORUGS4ZANFZSAYJA'),
            'two_factor_recovery_codes' => encrypt(json_encode(['valid-code', 'another-code'])),
            'two_factor_confirmed_at' => now(),
        ]);

        $challengeToken = $this->challengeFor($user);

        $this->postJson('/auth/two-factor-challenge', [
            'two_factor_token' => $challengeToken,
            'recovery_code' => 'valid-code',
        ])
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'user',
                    'token',
                ],
                'message',
            ]);
    }

    public function test_challenge_with_recovery_code_replaces_used_code(): void
    {
        $user = TwoFactorChallengeControllerTestUser::query()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
            'two_factor_secret' => encrypt('ORUGS4ZANFZSAYJA'),
            'two_factor_recovery_codes' => encrypt(json_encode(['valid-code', 'another-code'])),
            'two_factor_confirmed_at' => now(),
        ]);

        $challengeToken = $this->challengeFor($user);

        $this->postJson('/auth/two-factor-challenge', [
            'two_factor_token' => $challengeToken,
            'recovery_code' => 'valid-code',
        ])
            ->assertOk();

        $user->refresh();
        $codes = $user->recoveryCodes();

        $this->assertCount(2, $codes);
        $this->assertNotContains('valid-code', $codes);
        $this->assertContains('another-code', $codes);
    }

    public function test_challenge_rejects_invalid_totp_code(): void
    {
        $user = TwoFactorChallengeControllerTestUser::query()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
            'two_factor_secret' => encrypt('ORUGS4ZANFZSAYJA'),
            'two_factor_confirmed_at' => now(),
        ]);

        $challengeToken = $this->challengeFor($user);

        $this->postJson('/auth/two-factor-challenge', [
            'two_factor_token' => $challengeToken,
            'code' => '000000',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);
    }

    /**
     * The limit follows the account in the challenge, however often a new one is asked for.
     */
    public function test_the_guesses_are_counted_per_account_and_not_per_token(): void
    {
        Route::post('/limited/two-factor-challenge', [TwoFactorChallengeController::class, 'store'])
            ->middleware('throttle:magic-starter-2fa-challenge');
        $user = $this->userWithTwoFactor('first@example.com');
        $other = $this->userWithTwoFactor('second@example.com');
        $token = $this->challengeFor($user);
        $guess = fn (string $token, string $address): TestResponse => $this
            ->withServerVariables(['REMOTE_ADDR' => $address])
            ->postJson('/limited/two-factor-challenge', [
                'two_factor_token' => $token,
                'code' => '000000',
            ]);

        $guess($token, '203.0.113.7')->assertUnprocessable();
        $guess($token, '203.0.113.7')->assertUnprocessable();
        $guess($token, '203.0.113.8')->assertUnprocessable();
        $guess($this->challengeFor($user), '203.0.113.7')->assertUnprocessable();
        $guess($this->challengeFor($user), '203.0.113.8')->assertUnprocessable();

        $guess($token, '203.0.113.7')->assertTooManyRequests();
        $guess($this->challengeFor($user), '203.0.113.9')->assertTooManyRequests();
        $guess($this->challengeFor($other), '203.0.113.7')->assertUnprocessable();
    }

    /**
     * Whoever knew the old password can hold a challenge from before the reset.
     */
    public function test_a_challenge_a_password_reset_ended_spends_no_guess_of_the_account(): void
    {
        Route::post('/limited/two-factor-challenge', [TwoFactorChallengeController::class, 'store'])
            ->middleware('throttle:magic-starter-2fa-challenge');
        $user = $this->userWithTwoFactor('first@example.com');
        $ended = $this->challengeFor($user);
        $user->forceFill(['remember_token' => 'rotated'])->save();

        foreach (range(1, 6) as $ignored) {
            $this->postJson('/limited/two-factor-challenge', ['two_factor_token' => $ended, 'code' => '000000'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['two_factor_token']);
        }

        $this->postJson('/limited/two-factor-challenge', [
            'two_factor_token' => $this->challengeFor($user),
            'code' => app(TwoFactorAuthenticationProvider::class)->engine->getCurrentOtp($user->twoFactorSecret()),
        ])->assertOk();
    }

    /**
     * An old challenge is refused before a code is checked, so it is no guess, and
     * its holder must not be able to keep the account from signing in.
     */
    public function test_an_expired_challenge_spends_no_guess_of_the_account(): void
    {
        Route::post('/limited/two-factor-challenge', [TwoFactorChallengeController::class, 'store'])
            ->middleware('throttle:magic-starter-2fa-challenge');
        $user = $this->userWithTwoFactor('first@example.com');
        $expired = $this->challengeFor($user);
        $this->travel(6)->minutes();

        foreach (range(1, 6) as $ignored) {
            $this->postJson('/limited/two-factor-challenge', ['two_factor_token' => $expired, 'code' => '000000'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['two_factor_token']);
        }

        $this->postJson('/limited/two-factor-challenge', [
            'two_factor_token' => $this->challengeFor($user),
            'code' => app(TwoFactorAuthenticationProvider::class)->engine->getCurrentOtp($user->twoFactorSecret()),
        ])->assertOk();
    }

    /**
     * A web page of the same app hands its visitors values under the same key.
     */
    #[DataProvider('foreignValues')]
    public function test_a_value_encrypted_for_another_purpose_is_refused_and_counted(string $value, bool $serialize): void
    {
        Route::post('/limited/two-factor-challenge', [TwoFactorChallengeController::class, 'store'])
            ->middleware('throttle:magic-starter-2fa-challenge');
        $attempt = fn (): TestResponse => $this->postJson('/limited/two-factor-challenge', [
            'two_factor_token' => encrypt($value, $serialize),
            'code' => '000000',
        ]);

        foreach (range(1, 30) as $ignored) {
            $attempt()->assertUnprocessable()->assertJsonValidationErrors(['two_factor_token']);
        }

        $attempt()->assertTooManyRequests();
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function foreignValues(): array
    {
        return [
            'a cookie' => [str_repeat('a', 40) . '|session-id', false],
            'a serialized value' => ['anything', true],
            'a list where the account belongs' => ['{"user_id":["a","b"],"expires_at":9999999999}', false],
        ];
    }

    public function test_an_account_has_twenty_guesses_an_hour(): void
    {
        Route::post('/limited/two-factor-challenge', [TwoFactorChallengeController::class, 'store'])
            ->middleware('throttle:magic-starter-2fa-challenge');
        $user = $this->userWithTwoFactor('first@example.com');
        $guess = fn (): TestResponse => $this->postJson('/limited/two-factor-challenge', [
            'two_factor_token' => $this->challengeFor($user),
            'code' => '000000',
        ]);

        foreach (range(1, 20) as $attempt) {
            $guess()->assertUnprocessable();

            if ($attempt % 5 === 0) {
                $this->travel(61)->seconds();
            }
        }

        $guess()->assertTooManyRequests();
    }

    public function test_one_address_has_thirty_guesses_a_minute_over_every_token(): void
    {
        Route::post('/limited/two-factor-challenge', [TwoFactorChallengeController::class, 'store'])
            ->middleware('throttle:magic-starter-2fa-challenge');

        foreach (range(1, 30) as $attempt) {
            $this->postJson('/limited/two-factor-challenge', ['two_factor_token' => "made-up-{$attempt}", 'code' => '000000'])
                ->assertUnprocessable();
        }

        $this->postJson('/limited/two-factor-challenge', ['two_factor_token' => 'made-up', 'code' => '000000'])
            ->assertTooManyRequests();
    }

    private function userWithTwoFactor(string $email): TwoFactorChallengeControllerTestUser
    {
        return TwoFactorChallengeControllerTestUser::query()->create([
            'name' => 'Test User',
            'email' => $email,
            'password' => Hash::make('password'),
            'two_factor_secret' => encrypt(app(TwoFactorAuthenticationProvider::class)->engine->generateSecretKey()),
            'two_factor_confirmed_at' => now(),
        ]);
    }

    private function challengeFor(TwoFactorChallengeControllerTestUser $user): string
    {
        return TwoFactorChallengeToken::issue([
            'user_id' => $user->getKey(),
            'expires_at' => now()->addMinutes(5)->timestamp,
            'stamp' => SignInStamp::of($user),
        ]);
    }

    public function test_challenge_rejects_expired_token(): void
    {
        $user = TwoFactorChallengeControllerTestUser::query()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
            'two_factor_secret' => encrypt('ORUGS4ZANFZSAYJA'),
            'two_factor_confirmed_at' => now(),
        ]);

        $challengeToken = Crypt::encryptString(json_encode([
            'user_id' => $user->getKey(),
            'expires_at' => now()->subMinutes(1)->timestamp,
        ]));

        $this->postJson('/auth/two-factor-challenge', [
            'two_factor_token' => $challengeToken,
            'code' => '123456',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['two_factor_token']);
    }

    /**
     * A well-formed, unexpired token naming a user who is gone is refused the
     * same way a tampered one is.
     *
     * The account can disappear between the login that issued the challenge and
     * the code being typed: a deletion, or a consumer swapping the user model
     * under an already-issued token. The refusal deliberately reuses
     * `invalid_token` rather than saying the account is missing, because the
     * caller is unauthenticated at this point and a distinct sentence would
     * turn the challenge endpoint into an account-existence oracle.
     *
     * The message is asserted, not just the field: expiry refuses on the same
     * key, so a test that only checked `two_factor_token` would pass against
     * either branch.
     */
    public function test_challenge_rejects_a_token_naming_a_user_that_no_longer_exists(): void
    {
        $challengeToken = Crypt::encryptString(json_encode([
            'user_id' => (string) Str::uuid(),
            'expires_at' => now()->addMinutes(5)->timestamp,
        ]));

        $this->postJson('/auth/two-factor-challenge', [
            'two_factor_token' => $challengeToken,
            'code' => '123456',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'two_factor_token' => 'Invalid two-factor authentication token.',
            ]);
    }

    /**
     * The same refusal reaches the caller in the caller's language.
     */
    public function test_challenge_answers_an_unknown_user_in_the_callers_locale(): void
    {
        $this->app->setLocale('tr');

        $challengeToken = Crypt::encryptString(json_encode([
            'user_id' => (string) Str::uuid(),
            'expires_at' => now()->addMinutes(5)->timestamp,
        ]));

        $this->postJson('/auth/two-factor-challenge', [
            'two_factor_token' => $challengeToken,
            'code' => '123456',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'two_factor_token' => 'İki faktörlü doğrulama anahtarı geçersiz.',
            ]);
    }

    public function test_challenge_rejects_tampered_token(): void
    {
        $this->postJson('/auth/two-factor-challenge', [
            'two_factor_token' => 'invalid-base64-garbage',
            'code' => '123456',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['two_factor_token']);
    }

    public function test_challenge_rejects_invalid_recovery_code(): void
    {
        $user = TwoFactorChallengeControllerTestUser::query()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
            'two_factor_secret' => encrypt('ORUGS4ZANFZSAYJA'),
            'two_factor_recovery_codes' => encrypt(json_encode(['valid-code', 'another-code'])),
            'two_factor_confirmed_at' => now(),
        ]);

        $challengeToken = $this->challengeFor($user);

        $this->postJson('/auth/two-factor-challenge', [
            'two_factor_token' => $challengeToken,
            'recovery_code' => 'wrong-code',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['recovery_code']);
    }
}

final class TwoFactorChallengeControllerTestUser extends Model implements AuthenticatableContract
{
    use \AnilcanCakir\MagicStarter\Traits\HasProfilePhoto;
    use \AnilcanCakir\MagicStarter\Traits\HasTeams;
    use \AnilcanCakir\MagicStarter\Traits\TwoFactorAuthenticatable;
    use AuthenticatableTrait;
    use Authorizable;
    use HasUuids;

    protected $table = 'users';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    public function createToken(string $name): object
    {
        return new class
        {
            public string $plainTextToken = 'test-token';

            public object $accessToken;

            public function __construct()
            {
                $this->accessToken = new class
                {
                    public function forceFill(): self
                    {
                        return $this;
                    }

                    public function save(): bool
                    {
                        return true;
                    }
                };
            }
        };
    }

    public function currentAccessToken(): mixed
    {
        return null;
    }

    public function allTeams()
    {
        return collect();
    }

    public function getCurrentTeamOrPersonal(): mixed
    {
        return null;
    }
}
