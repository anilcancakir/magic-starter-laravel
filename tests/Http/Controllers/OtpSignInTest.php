<?php

namespace AnilcanCakir\MagicStarter\Tests\Http\Controllers;

use AnilcanCakir\MagicStarter\Actions\CacheOtpVerifier;
use AnilcanCakir\MagicStarter\Actions\Exceptions\OtpSignInRefused;
use AnilcanCakir\MagicStarter\Actions\LogOtpProvider;
use AnilcanCakir\MagicStarter\Actions\SendEmailOtpCode;
use AnilcanCakir\MagicStarter\Contracts\ResolvesOtpUsers;
use AnilcanCakir\MagicStarter\Contracts\SendsEmailOtpCodes;
use AnilcanCakir\MagicStarter\Contracts\SendsOtpCodes;
use AnilcanCakir\MagicStarter\Contracts\UpdatesUserProfiles;
use AnilcanCakir\MagicStarter\Contracts\VerifiesOtpCodes;
use AnilcanCakir\MagicStarter\Events\UnverifiedAccountClaimed;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Models\SocialAccount;
use AnilcanCakir\MagicStarter\Notifications\EmailOtpNotification;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use AnilcanCakir\MagicStarter\Traits\HasGuestSupport;
use AnilcanCakir\MagicStarter\Traits\HasSocialAccounts;
use AnilcanCakir\MagicStarter\Traits\MustVerifyEmail as VerifiesEmail;
use AnilcanCakir\MagicStarter\Traits\TwoFactorAuthenticatable;
use Closure;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\SanctumServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * One-time codes over both channels, through the package's own throttled routes.
 *
 * Every delivery is recorded by a bound sender, so a test reads the code the
 * way its owner would. Each request comes from the address the test names,
 * because the recipient limits have to hold across addresses.
 */
final class OtpSignInTest extends TestCase
{
    private const EMAIL = 'ada@example.com';

    private const PHONE = '+14155552671';

    private OtpSignInTestOutbox $outbox;

    private int $address = 0;

    /**
     * @param  \Illuminate\Foundation\Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            SanctumServiceProvider::class,
            ...parent::getPackageProviders($app),
        ];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $app['config']->set('auth.providers.users.model', OtpSignInTestUser::class);
        $app['config']->set('magic-starter.models.user', OtpSignInTestUser::class);
        $app['config']->set('magic-starter.features', $this->features());
    }

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::useUserModel(OtpSignInTestUser::class);

        $this->outbox = new OtpSignInTestOutbox;
        $this->app->instance(SendsOtpCodes::class, $this->outbox);
        $this->app->instance(SendsEmailOtpCodes::class, new class($this->outbox) implements SendsEmailOtpCodes
        {
            public function __construct(private OtpSignInTestOutbox $outbox) {}

            public function send(string $email, string $code): void
            {
                $this->outbox->send($email, $code);
            }
        });

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique()->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('phone')->nullable();
            $table->string('password')->nullable();
            $table->rememberToken();
            $table->boolean('is_guest')->default(false);
            $table->string('device_id')->unique()->nullable();
            $table->string('locale')->default('en');
            $table->string('timezone')->default('UTC');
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
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();
        parent::tearDown();
    }

    // Identifiers

    public function test_an_email_code_signs_in_its_account_whatever_the_case(): void
    {
        $user = $this->makeUser([
            'email_verified_at' => now(),
        ]);

        $this->requestCode(['email' => 'Ada@Example.COM'])
            ->assertOk()
            ->assertExactJson([
                'message' => 'OTP sent successfully',
                'expires_in' => CacheOtpVerifier::TTL_SECONDS,
            ]);

        $this->assertSame([self::EMAIL], array_keys($this->outbox->codes));

        $this->submitCode(['email' => 'ADA@example.com', 'code' => $this->outbox->codes[self::EMAIL]])
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->getKey())
            ->assertJsonStructure([
                'data' => [
                    'user',
                    'token',
                ],
                'message',
            ]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function endpoints(): array
    {
        return [
            'send' => ['/auth/otp/send'],
            'verify' => ['/auth/otp/verify'],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_both_identifiers_are_refused(string $endpoint): void
    {
        $this->postJson($endpoint, ['email' => self::EMAIL, 'phone' => self::PHONE, 'code' => '123456'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'phone']);
    }

    #[DataProvider('endpoints')]
    public function test_neither_identifier_is_refused(string $endpoint): void
    {
        $this->postJson($endpoint, ['code' => '123456'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'phone']);
    }

    #[DataProvider('endpoints')]
    public function test_an_identifier_that_is_not_a_string_is_refused(string $endpoint): void
    {
        $this->postJson($endpoint, ['email' => [self::EMAIL], 'code' => '123456'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    /**
     * An app may switch Laravel's trimming off. The limiter trims the phone, so
     * a code cached under the untrimmed one would be counted in another bucket.
     */
    #[DataProvider('endpoints')]
    public function test_a_phone_with_a_trailing_newline_is_refused(string $endpoint): void
    {
        $this->withoutMiddleware(TrimStrings::class);

        $this->postJson($endpoint, ['phone' => self::PHONE . "\n", 'code' => '123456'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone']);

        $this->assertSame([], $this->outbox->codes);
    }

    #[DataProvider('endpoints')]
    public function test_an_email_is_refused_while_only_the_phone_channel_is_on(string $endpoint): void
    {
        config(['magic-starter.features' => [Features::phoneOtp()]]);

        $this->postJson($endpoint, ['email' => self::EMAIL, 'code' => '123456'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone']);

        $this->assertSame([], $this->outbox->codes);
    }

    #[DataProvider('endpoints')]
    public function test_a_phone_is_refused_while_only_the_email_channel_is_on(string $endpoint): void
    {
        config(['magic-starter.features' => [Features::emailOtp()]]);

        $this->postJson($endpoint, ['phone' => self::PHONE, 'code' => '123456'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'phone']);
    }

    #[DataProvider('recipients')]
    public function test_the_send_answer_does_not_tell_whether_an_account_exists(string $field, string $recipient): void
    {
        $this->makeUser([
            'email_verified_at' => now(),
            'phone' => self::PHONE,
        ]);
        $nobody = $field === 'email' ? 'nobody@example.com' : '+14155550000';

        $known = $this->requestCode([$field => $recipient]);
        $unknown = $this->requestCode([$field => $nobody]);

        $this->assertSame($known->status(), $unknown->status());
        $this->assertSame($known->getContent(), $unknown->getContent());
        $this->assertCount(2, $this->outbox->codes);
    }

    #[DataProvider('recipients')]
    public function test_only_a_sent_code_says_how_long_it_works(string $field, string $recipient): void
    {
        $this->requestCode([$field => $recipient], '203.0.113.7')
            ->assertOk()
            ->assertExactJson([
                'message' => 'OTP sent successfully',
                'expires_in' => CacheOtpVerifier::TTL_SECONDS,
            ]);

        $this->requestCode([$field => $recipient], '203.0.113.7')
            ->assertTooManyRequests()
            ->assertJsonMissingPath('expires_in');

        $this->requestCode([$field => 'nobody'])
            ->assertUnprocessable()
            ->assertJsonMissingPath('expires_in');
    }

    // Registration

    #[DataProvider('recipients')]
    public function test_a_right_code_for_nobody_answers_404_while_registration_is_off(string $field, string $recipient): void
    {
        $this->requestCode([$field => $recipient])->assertOk();

        $this->submitCode([$field => $recipient, 'code' => $this->outbox->codes[$recipient]])
            ->assertNotFound()
            ->assertExactJson([
                'message' => 'User not found',
            ]);

        $this->assertSame(0, OtpSignInTestUser::query()->count());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function recipients(): array
    {
        return [
            'email' => ['email', self::EMAIL],
            'phone' => ['phone', self::PHONE],
        ];
    }

    public function test_a_right_email_code_creates_a_verified_passwordless_account(): void
    {
        config(['magic-starter.otp.registration' => true]);
        Event::fake([
            Registered::class,
            Verified::class,
        ]);

        $this->requestCode(['email' => self::EMAIL])->assertOk();

        $response = $this->submitCode(
            [
                'email' => 'Ada@Example.com',
                'code' => $this->outbox->codes[self::EMAIL],
                'name' => 'Ada Lovelace',
            ],
            [
                'Accept-Language' => 'tr-TR,tr;q=0.9',
                'X-Timezone' => 'Europe/Istanbul',
            ],
        )->assertOk();

        $user = OtpSignInTestUser::query()->sole();
        $response
            ->assertJsonPath('data.user.id', $user->getKey())
            ->assertJsonStructure([
                'data' => [
                    'token',
                ],
            ]);

        $this->assertSame(self::EMAIL, $user->email);
        $this->assertSame('Ada Lovelace', $user->name);
        $this->assertNotNull($user->email_verified_at);
        $this->assertNull($user->password);
        $this->assertSame('tr', $user->locale);
        $this->assertSame('Europe/Istanbul', $user->timezone);
        Event::assertDispatchedTimes(Registered::class, 1);
        Event::assertDispatchedTimes(Verified::class, 1);
    }

    public function test_a_right_phone_code_creates_an_account_on_the_number(): void
    {
        config(['magic-starter.otp.registration' => true]);
        Event::fake([
            Registered::class,
            Verified::class,
        ]);

        $this->requestCode(['phone' => self::PHONE])->assertOk();
        $this->submitCode(['phone' => self::PHONE, 'code' => $this->outbox->codes[self::PHONE]])
            ->assertOk()
            ->assertJsonPath('data.user.phone', self::PHONE);

        $user = OtpSignInTestUser::query()->sole();
        $this->assertNull($user->email);
        $this->assertNull($user->email_verified_at);
        $this->assertNull($user->password);
        $this->assertSame('User', $user->name);
        Event::assertDispatchedTimes(Registered::class, 1);
        Event::assertNotDispatched(Verified::class);
    }

    public function test_a_nameless_account_is_named_after_its_address(): void
    {
        config(['magic-starter.otp.registration' => true]);

        $this->requestCode(['email' => 'ada.l@example.com'])->assertOk();
        $this->submitCode(['email' => 'ada.l@example.com', 'code' => $this->outbox->codes['ada.l@example.com']])
            ->assertOk()
            ->assertJsonPath('data.user.name', 'ada.l');
    }

    public function test_an_invalid_name_is_refused_before_the_code_is_spent(): void
    {
        config(['magic-starter.otp.registration' => true]);
        $this->requestCode(['email' => self::EMAIL])->assertOk();
        $payload = [
            'email' => self::EMAIL,
            'code' => $this->outbox->codes[self::EMAIL],
        ];

        $this->submitCode([...$payload, 'name' => str_repeat('a', 256)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);
        $this->submitCode($payload)->assertOk();
    }

    /**
     * Another sign-up (a social one, say) may take the address between the
     * empty lookup and the insert; the code still proves the mailbox, so the
     * winner's account answers instead of an error.
     */
    public function test_a_sign_up_that_loses_the_race_signs_in_the_winner(): void
    {
        config(['magic-starter.otp.registration' => true]);
        $this->requestCode(['email' => self::EMAIL])->assertOk();

        // Commits right after the empty lookup, before the loser's transaction opens.
        $winner = null;
        DB::listen(function (QueryExecuted $query) use (&$winner): void {
            if ($winner === null && str_starts_with($query->sql, 'select * from "users" where "email"')) {
                $winner = $this->makeUser([
                    'email_verified_at' => now(),
                ]);
            }
        });

        $response = $this->submitCode(['email' => self::EMAIL, 'code' => $this->outbox->codes[self::EMAIL]]);

        $response->assertOk()->assertJsonPath('data.user.id', $winner->getKey());
        $this->assertSame(1, OtpSignInTestUser::query()->count());
    }

    // Unverified accounts

    public function test_an_unverified_account_is_claimed_from_whoever_registered_it(): void
    {
        $this->socialAccountsTable();
        $user = $this->makeUser([
            'phone' => self::PHONE,
            'remember_token' => 'pre-registrant',
        ]);
        $user->createToken('pre-registrant');
        $this->link($user, confirmed: false);
        Event::fake([
            Verified::class,
        ]);

        $this->requestCode(['email' => self::EMAIL])->assertOk();
        $this->submitCode(['email' => self::EMAIL, 'code' => $this->outbox->codes[self::EMAIL]])
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->getKey());

        $claimed = $user->fresh();
        $this->assertNotNull($claimed->email_verified_at);
        $this->assertNull($claimed->password);
        $this->assertNull($claimed->phone);
        $this->assertNotSame('pre-registrant', $claimed->remember_token);
        $this->assertSame(['auth_token'], DB::table('personal_access_tokens')->pluck('name')->all());
        $this->assertSame(0, SocialAccount::query()->count());
        Event::assertDispatchedTimes(Verified::class, 1);
    }

    /**
     * The number signs in from the day phone codes are turned on, so it may not wait on the account until then.
     */
    public function test_a_claim_drops_the_phone_while_phone_codes_are_off(): void
    {
        config(['magic-starter.features' => [Features::emailOtp()]]);
        $user = $this->makeUser(['phone' => self::PHONE]);

        $this->requestCode(['email' => self::EMAIL])->assertOk();
        $this->submitCode(['email' => self::EMAIL, 'code' => $this->outbox->codes[self::EMAIL]])->assertOk();

        $this->assertNull($user->fresh()->phone);
    }

    public function test_a_claim_hands_the_account_to_a_listener_once_every_way_in_is_gone(): void
    {
        $user = $this->makeUser([
            'phone' => self::PHONE,
            'remember_token' => 'pre-registrant',
        ]);
        $user->createToken('pre-registrant');
        $seen = [];
        $outside = DB::transactionLevel();
        Event::listen(UnverifiedAccountClaimed::class, function (UnverifiedAccountClaimed $event) use (&$seen): void {
            $row = DB::table('users')->where('id', $event->user->getAuthIdentifier())->sole();
            $seen[] = [
                'via' => $event->via,
                'email' => $row->email,
                'password' => $row->password,
                'phone' => $row->phone,
                'verified' => $row->email_verified_at,
                'tokens' => DB::table('personal_access_tokens')->count(),
                'level' => DB::transactionLevel(),
            ];
        });
        Event::listen(Verified::class, function () use (&$seen): void {
            $seen[] = 'verified';
        });

        $this->requestCode(['email' => self::EMAIL])->assertOk();
        $this->submitCode(['email' => self::EMAIL, 'code' => $this->outbox->codes[self::EMAIL]])
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->getKey());

        $this->assertSame(
            [
                [
                    'via' => 'otp',
                    'email' => self::EMAIL,
                    'password' => null,
                    'phone' => null,
                    'verified' => null,
                    'tokens' => 0,
                    'level' => $outside + 1,
                ],
                'verified',
            ],
            $seen,
        );
    }

    public function test_a_listener_that_throws_leaves_the_account_as_it_was(): void
    {
        $user = $this->makeUser([
            'phone' => self::PHONE,
            'remember_token' => 'pre-registrant',
        ]);
        $user->createToken('pre-registrant');
        $before = DB::table('users')->sole();
        Event::listen(UnverifiedAccountClaimed::class, function (): void {
            throw new RuntimeException('The listener failed.');
        });

        $this->requestCode(['email' => self::EMAIL])->assertOk();
        $this->submitCode(['email' => self::EMAIL, 'code' => $this->outbox->codes[self::EMAIL]])
            ->assertInternalServerError();

        $this->assertEquals($before, DB::table('users')->sole());
        $this->assertNotNull($before->password);
        $this->assertNull($before->email_verified_at);
        $this->assertSame(['pre-registrant'], DB::table('personal_access_tokens')->pluck('name')->all());
    }

    /**
     * @param  array<string, mixed>|null  $attributes  The account on the address, or null for none.
     */
    #[DataProvider('signInsThatClaimNothing')]
    public function test_a_sign_in_that_claims_nothing_dispatches_no_claim(?array $attributes, int $status): void
    {
        config([
            'magic-starter.features' => [...$this->features(), Features::twoFactorAuthentication()],
            'magic-starter.otp.registration' => true,
        ]);
        Event::fake([
            UnverifiedAccountClaimed::class,
        ]);

        if ($attributes !== null) {
            $this->makeUser($attributes);
        }

        $this->requestCode(['email' => self::EMAIL])->assertOk();
        $this->submitCode(['email' => self::EMAIL, 'code' => $this->outbox->codes[self::EMAIL]])
            ->assertStatus($status);

        Event::assertNotDispatched(UnverifiedAccountClaimed::class);
    }

    /**
     * @return array<string, array{array<string, mixed>|null, int}>
     */
    public static function signInsThatClaimNothing(): array
    {
        return [
            'a settled account' => [['email_verified_at' => '2026-12-01 00:00:00'], 200],
            'a confirmed second factor' => [
                ['two_factor_secret' => 'secret', 'two_factor_confirmed_at' => '2026-12-01 00:00:00'],
                200,
            ],
            'a refused guest' => [['is_guest' => true], 409],
            'a new account' => [null, 200],
        ];
    }

    public function test_a_claim_without_a_listener_keeps_the_other_columns(): void
    {
        $user = $this->makeUser([
            'name' => 'Typed by the first registrant',
            'locale' => 'tr',
            'timezone' => 'Europe/Istanbul',
        ]);

        $this->requestCode(['email' => self::EMAIL])->assertOk();
        $this->submitCode(['email' => self::EMAIL, 'code' => $this->outbox->codes[self::EMAIL]])->assertOk();

        $claimed = $user->fresh();
        $this->assertNotNull($claimed->email_verified_at);
        $this->assertSame('Typed by the first registrant', $claimed->name);
        $this->assertSame('tr', $claimed->locale);
        $this->assertSame('Europe/Istanbul', $claimed->timezone);
    }

    public function test_a_verified_account_keeps_its_password_and_sessions(): void
    {
        $user = $this->makeUser([
            'email_verified_at' => now(),
        ]);
        $user->createToken('laptop');

        $this->requestCode(['email' => self::EMAIL])->assertOk();
        $this->submitCode(['email' => self::EMAIL, 'code' => $this->outbox->codes[self::EMAIL]])->assertOk();

        $this->assertSame($user->password, $user->fresh()->password);
        $this->assertSame(2, DB::table('personal_access_tokens')->count());
    }

    public function test_an_unverified_account_a_provider_proved_an_owner_for_is_refused(): void
    {
        $this->socialAccountsTable();
        $user = $this->makeUser();
        $this->link($user, confirmed: true);

        $this->requestCode(['email' => self::EMAIL])->assertOk();
        $this->submitCode(['email' => self::EMAIL, 'code' => $this->outbox->codes[self::EMAIL]])
            ->assertConflict()
            ->assertJsonPath('code', 'email_unconfirmed')
            ->assertJsonPath('message', __('magic-starter::auth.otp.email_unconfirmed'));

        $this->assertSame($user->password, $user->fresh()->password);
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
    }

    /**
     * A guest types any address it likes and its device id keeps opening the
     * row, so a code for that address must not sign its owner in there.
     */
    public function test_a_guest_holding_the_address_is_refused(): void
    {
        $this->makeUser([
            'password' => null,
            'is_guest' => true,
            'device_id' => 'device-1',
        ]);

        $this->requestCode(['email' => self::EMAIL])->assertOk();
        $this->submitCode(['email' => self::EMAIL, 'code' => $this->outbox->codes[self::EMAIL]])
            ->assertConflict()
            ->assertJsonPath('code', 'email_unconfirmed');
    }

    public function test_a_guest_still_signs_in_by_its_phone(): void
    {
        $guest = $this->makeUser([
            'email' => null,
            'password' => null,
            'phone' => self::PHONE,
            'is_guest' => true,
        ]);

        $this->requestCode(['phone' => self::PHONE])->assertOk();
        $this->submitCode(['phone' => self::PHONE, 'code' => $this->outbox->codes[self::PHONE]])
            ->assertOk()
            ->assertJsonPath('data.user.id', $guest->getKey());
    }

    // Two-factor

    #[DataProvider('recipients')]
    public function test_a_confirmed_second_factor_is_challenged(string $field, string $recipient): void
    {
        config(['magic-starter.features' => [...$this->features(), Features::twoFactorAuthentication()]]);
        $this->makeUser([
            'email_verified_at' => now(),
            'phone' => self::PHONE,
            'two_factor_secret' => encrypt('secret'),
            'two_factor_confirmed_at' => now(),
        ]);

        $this->requestCode([$field => $recipient])->assertOk();
        $this->submitCode([$field => $recipient, 'code' => $this->outbox->codes[$recipient]])
            ->assertOk()
            ->assertJsonPath('two_factor', true)
            ->assertJsonStructure(['two_factor_token'])
            ->assertJsonMissingPath('data');

        $this->assertSame(0, DB::table('personal_access_tokens')->count());
    }

    public function test_an_unverified_account_with_a_second_factor_is_challenged_and_not_claimed(): void
    {
        config(['magic-starter.features' => [...$this->features(), Features::twoFactorAuthentication()]]);
        $user = $this->makeUser([
            'two_factor_secret' => encrypt('secret'),
            'two_factor_confirmed_at' => now(),
        ]);

        $this->requestCode(['email' => self::EMAIL])->assertOk();
        $this->submitCode(['email' => self::EMAIL, 'code' => $this->outbox->codes[self::EMAIL]])
            ->assertOk()
            ->assertJsonPath('two_factor', true);

        $this->assertSame($user->password, $user->fresh()->password);
        $this->assertNull($user->fresh()->email_verified_at);
    }

    /**
     * MySQL's default collation holds `à` equal to `a`, so the lookup can return
     * an account whose mailbox the code never reached. SQLite compares as the
     * column says, which stands in for it here.
     */
    #[DataProvider('registrationSettings')]
    public function test_a_code_for_a_lookalike_address_does_not_open_the_account_it_resembles(bool $registration): void
    {
        config(['magic-starter.otp.registration' => $registration]);
        DB::connection()->getPdo()->sqliteCreateCollation(
            'accent_blind',
            fn (string $a, string $b): int => strcmp(str_replace('à', 'a', $a), str_replace('à', 'a', $b)),
        );
        Schema::table('users', function (Blueprint $table): void {
            $table->string('email')->nullable()->collation('accent_blind')->change();
        });
        $this->makeUser([
            'email' => 'victim@gmail.com',
            'email_verified_at' => now(),
        ]);
        $this->requestCode(['email' => 'victim@gmàil.com'])->assertOk();

        $this->submitCode([
            'email' => 'victim@gmàil.com',
            'code' => $this->outbox->codes['victim@gmàil.com'],
        ])
            ->assertConflict()
            ->assertJsonMissingPath('data.token');
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function registrationSettings(): array
    {
        return [
            'registration off' => [false],
            'registration on' => [true],
        ];
    }

    /**
     * Without the reset, somebody who proved their own mailbox could move the
     * account to another address and wait in it for that address's owner.
     */
    public function test_an_email_change_has_to_be_proven_again_without_email_verification(): void
    {
        $user = $this->makeUser([
            'email' => 'mallory@example.com',
            'email_verified_at' => now(),
        ]);
        $user->createToken('mallory');

        app(UpdatesUserProfiles::class)->update($user, ['email' => self::EMAIL]);
        $this->requestCode(['email' => self::EMAIL])->assertOk();
        $this->submitCode([
            'email' => self::EMAIL,
            'code' => $this->outbox->codes[self::EMAIL],
        ])->assertOk();

        $this->assertSame(1, $user->tokens()->count(), 'Only the session of the proven owner is left.');
    }

    /**
     * Nothing marks such an account as claimed, so a code cannot tell its
     * mailbox owner from whoever typed the address in.
     */
    public function test_a_model_without_the_verification_contract_needs_a_proven_address(): void
    {
        config(['magic-starter.models.user' => OtpSignInTestPlainUser::class]);
        MagicStarter::useUserModel(OtpSignInTestPlainUser::class);
        $user = $this->makeUser();
        $this->requestCode(['email' => self::EMAIL])->assertOk();

        $this->submitCode(['email' => self::EMAIL, 'code' => $this->outbox->codes[self::EMAIL]])
            ->assertConflict()
            ->assertJsonPath('code', 'email_unconfirmed');

        $user->forceFill(['email_verified_at' => now()])->save();
        $this->travel(31)->seconds();
        $this->requestCode(['email' => self::EMAIL])->assertOk();
        $this->submitCode(['email' => self::EMAIL, 'code' => $this->outbox->codes[self::EMAIL]])->assertOk();
    }

    public function test_an_address_held_by_a_row_the_query_hides_is_refused(): void
    {
        config(['magic-starter.otp.registration' => true]);
        $this->makeUser();
        OtpSignInTestUser::addGlobalScope('hidden', fn (Builder $query) => $query->whereKey('none'));
        $this->requestCode(['email' => self::EMAIL])->assertOk();

        try {
            $this->submitCode(['email' => self::EMAIL, 'code' => $this->outbox->codes[self::EMAIL]])
                ->assertConflict()
                ->assertJsonPath('code', 'email_unconfirmed');
        } finally {
            OtpSignInTestUser::clearBootedModels();
            OtpSignInTestUser::setAllGlobalScopes([]);
        }
    }

    public function test_a_host_refuses_with_a_code_of_its_own(): void
    {
        $this->mock(ResolvesOtpUsers::class)
            ->shouldReceive('resolve')
            ->andThrow(new OtpSignInRefused('account_banned', 'This account is closed.'));
        $this->requestCode(['email' => self::EMAIL])->assertOk();

        $this->submitCode(['email' => self::EMAIL, 'code' => $this->outbox->codes[self::EMAIL]])
            ->assertConflict()
            ->assertExactJson([
                'message' => 'This account is closed.',
                'code' => 'account_banned',
            ]);
    }

    // Limits

    /**
     * One address asking for codes again and again must not use up the sends
     * the owner needs, nor hold the wait between two of them.
     */
    #[DataProvider('recipients')]
    public function test_one_address_cannot_use_up_the_sends_of_a_recipient(string $field, string $recipient): void
    {
        $this->freezeSecond();

        foreach (range(1, 3) as $ignored) {
            $this->requestCode([$field => $recipient], '203.0.113.7')->assertOk();
            $this->travel(31)->seconds();
        }

        foreach (range(1, 5) as $ignored) {
            $this->requestCode([$field => $recipient], '203.0.113.7')->assertTooManyRequests();
        }

        $this->requestCode([$field => $recipient], '203.0.113.8')->assertOk();
    }

    public function test_a_resend_tapped_too_early_costs_no_send(): void
    {
        $this->freezeSecond();
        $this->requestCode(['email' => self::EMAIL], '203.0.113.7')->assertOk();

        foreach (range(1, 4) as $ignored) {
            $this->requestCode(['email' => self::EMAIL], '203.0.113.7')->assertTooManyRequests();
        }

        $this->travel(31)->seconds();
        $this->requestCode(['email' => self::EMAIL], '203.0.113.7')->assertOk();
    }

    public function test_one_address_cannot_burn_the_code_of_a_recipient(): void
    {
        $this->makeUser([
            'email_verified_at' => now(),
        ]);
        $this->requestCode(['email' => self::EMAIL])->assertOk();
        $code = $this->outbox->codes[self::EMAIL];
        $guess = [
            'email' => self::EMAIL,
            'code' => $this->wrong($code),
        ];

        foreach (range(1, 5) as $ignored) {
            $this->submitCode($guess, address: '203.0.113.7')->assertUnauthorized();
        }
        $this->travel(61)->seconds();
        foreach (range(1, 5) as $ignored) {
            $this->submitCode($guess, address: '203.0.113.7')->assertTooManyRequests();
        }

        $this->submitCode(['email' => self::EMAIL, 'code' => $code])->assertOk();
    }

    #[DataProvider('recipients')]
    public function test_a_new_code_gives_the_same_address_its_guesses_back(string $field, string $recipient): void
    {
        $this->makeUser([
            'email_verified_at' => now(),
            'phone' => self::PHONE,
        ]);
        $this->freezeSecond();
        $this->requestCode([$field => $recipient], '203.0.113.7')->assertOk();
        $code = $this->outbox->codes[$recipient];

        foreach (range(1, 5) as $ignored) {
            $this->submitCode([$field => $recipient, 'code' => $this->wrong($code)], address: '203.0.113.7')
                ->assertUnauthorized();
        }
        $this->submitCode([$field => $recipient, 'code' => $code], address: '203.0.113.7')
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', 300);

        $this->travel(31)->seconds();
        $this->requestCode([$field => $recipient], '203.0.113.7')->assertOk();
        $this->submitCode(
            [$field => $recipient, 'code' => $this->outbox->codes[$recipient]],
            address: '203.0.113.7',
        )->assertOk();
    }

    /**
     * The count restarts with every send, so it must run the same for a recipient
     * nobody holds, or the refusals would tell which addresses have an account.
     */
    public function test_the_guess_count_does_not_tell_whether_an_account_exists(): void
    {
        $this->makeUser([
            'email_verified_at' => now(),
        ]);
        $this->freezeSecond();

        $known = $this->guessThroughTwoCodes(self::EMAIL, '203.0.113.7');
        $this->travel(1)->hours();
        $unknown = $this->guessThroughTwoCodes('nobody@example.com', '203.0.113.8');

        $this->assertSame($known, $unknown);
        $this->assertSame(
            [401, 200, 401, 401, 401, 401, 401, 429, 200, 401, 401, 401, 401, 401, 429],
            array_column($known, 'status'),
        );
    }

    /**
     * Only an account, or one the sign-in creates, uses a code, so a count that
     * restarts with the use would tell a stranger that the address has one.
     */
    #[DataProvider('recipients')]
    public function test_the_guess_count_does_not_tell_that_a_code_was_used(string $field, string $recipient): void
    {
        $this->makeUser([
            'email_verified_at' => now(),
            'phone' => self::PHONE,
        ]);
        $this->freezeSecond();
        $this->requestCode([$field => $recipient])->assertOk();
        $code = $this->outbox->codes[$recipient];
        $stranger = fn (): TestResponse => $this->submitCode(
            [$field => $recipient, 'code' => $this->wrong($code)],
            address: '203.0.113.7',
        );

        $remaining = [
            $stranger()->headers->get('X-RateLimit-Remaining'),
            $stranger()->headers->get('X-RateLimit-Remaining'),
        ];
        $this->submitCode([$field => $recipient, 'code' => $code], address: '203.0.113.8')->assertOk();

        foreach (range(1, 3) as $ignored) {
            $remaining[] = $stranger()->assertUnauthorized()->headers->get('X-RateLimit-Remaining');
        }

        $this->assertSame(['4', '3', '2', '1', '0'], $remaining);
        $stranger()->assertTooManyRequests();
    }

    public function test_two_addresses_do_not_share_a_guess_count(): void
    {
        $this->requestCode(['email' => self::EMAIL])->assertOk();
        $guess = [
            'email' => self::EMAIL,
            'code' => $this->wrong($this->outbox->codes[self::EMAIL]),
        ];

        foreach (range(1, 5) as $ignored) {
            $this->submitCode($guess, address: '203.0.113.7')->assertUnauthorized();
        }

        $this->submitCode($guess, address: '203.0.113.7')->assertTooManyRequests();
        $this->submitCode($guess, address: '203.0.113.8')->assertUnauthorized();
    }

    public function test_guesses_for_a_recipient_without_a_code_are_still_limited(): void
    {
        $guess = [
            'email' => self::EMAIL,
            'code' => '000000',
        ];

        foreach (range(1, 5) as $ignored) {
            $this->submitCode($guess, address: '203.0.113.7')->assertUnauthorized();
        }

        $this->submitCode($guess, address: '203.0.113.7')->assertTooManyRequests();
    }

    public function test_the_case_of_an_email_opens_no_second_guess_count(): void
    {
        $this->requestCode(['email' => self::EMAIL])->assertOk();
        $wrong = $this->wrong($this->outbox->codes[self::EMAIL]);

        foreach ([self::EMAIL, 'ADA@example.com', 'Ada@Example.com', ' ada@EXAMPLE.com ', self::EMAIL] as $spelling) {
            $this->submitCode(['email' => $spelling, 'code' => $wrong], address: '203.0.113.7')->assertUnauthorized();
        }

        $this->submitCode(['email' => 'ADA@EXAMPLE.COM', 'code' => $wrong], address: '203.0.113.7')
            ->assertTooManyRequests();
    }

    public function test_one_address_sends_to_thirty_recipients_in_a_window(): void
    {
        $this->freezeSecond();

        foreach (range(1, 30) as $number) {
            $this->requestCode(['email' => "person{$number}@example.com"], '203.0.113.7')->assertOk();
        }

        $this->requestCode(['email' => 'person31@example.com'], '203.0.113.7')
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', 15 * 60);
        $this->requestCode(['email' => 'person31@example.com'], '203.0.113.8')->assertOk();
    }

    public function test_one_address_guesses_for_thirty_recipients_a_minute(): void
    {
        $this->freezeSecond();

        foreach (range(1, 30) as $number) {
            $this->submitCode(
                ['email' => "person{$number}@example.com", 'code' => '000000'],
                address: '203.0.113.7',
            )->assertUnauthorized();
        }

        $this->submitCode(['email' => 'person31@example.com', 'code' => '000000'], address: '203.0.113.7')
            ->assertTooManyRequests();
    }

    #[DataProvider('recipients')]
    public function test_a_resend_waits_thirty_seconds_across_addresses(string $field, string $recipient): void
    {
        $this->freezeSecond();
        $this->requestCode([$field => $recipient])->assertOk();

        $this->requestCode([$field => $recipient])
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', 30);

        $this->travel(31)->seconds();
        $this->requestCode([$field => $recipient])->assertOk();
    }

    #[DataProvider('recipients')]
    public function test_a_recipient_gets_five_codes_in_fifteen_minutes_across_addresses(
        string $field,
        string $recipient,
    ): void {
        $this->freezeSecond();

        foreach (range(1, 5) as $ignored) {
            $this->requestCode([$field => $recipient])->assertOk();
            $this->travel(31)->seconds();
        }

        $this->requestCode([$field => $recipient])
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', 15 * 60 - 5 * 31);

        $this->travel(15)->minutes();
        $this->requestCode([$field => $recipient])->assertOk();
    }

    /**
     * An address nobody holds is refused at the same send with the same answer, so the cap tells nothing about one.
     */
    #[DataProvider('recipients')]
    public function test_a_recipient_gets_a_day_of_codes_across_addresses(string $field, string $recipient): void
    {
        config(['magic-starter.otp.max_sends_per_day' => 3]);
        $this->freezeSecond();
        $this->makeUser(['email_verified_at' => now(), 'phone' => self::PHONE]);

        $unknown = $field === 'email' ? 'nobody@example.com' : '+14155550000';

        foreach (['203.0.113.7', '203.0.113.7', '203.0.113.8'] as $address) {
            $this->requestCode([$field => $recipient], $address)->assertOk();
            $this->requestCode([$field => $unknown], $address)->assertOk();
            $this->travel(1)->hours();
        }

        $known = $this->requestCode([$field => $recipient], '203.0.113.8')
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', 21 * 3600);
        $other = $this->requestCode([$field => $unknown], '203.0.113.8')
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', 21 * 3600);
        $this->assertSame($known->json('message'), $other->json('message'));

        $this->travel(21)->hours();
        $this->requestCode([$field => $recipient], '203.0.113.8')->assertOk();
    }

    /**
     * Past the day's codes a recipient still gets one an hour, for whoever asks
     * from an address that sent it none that day.
     */
    #[DataProvider('recipients')]
    public function test_past_the_day_limit_a_new_address_gets_one_code_an_hour(string $field, string $recipient): void
    {
        config(['magic-starter.otp.max_sends_per_day' => 2]);
        $this->freezeSecond();
        $this->makeUser(['email_verified_at' => now(), 'phone' => self::PHONE]);
        $unknown = $field === 'email' ? 'nobody@example.com' : '+14155550000';
        $send = function (string $address) use ($field, $recipient, $unknown): TestResponse {
            $known = $this->requestCode([$field => $recipient], $address);
            $other = $this->requestCode([$field => $unknown], $address);
            $this->assertSame($known->status(), $other->status());
            $this->assertSame($known->headers->get('Retry-After'), $other->headers->get('Retry-After'));
            $this->travel(1)->minutes();

            return $known;
        };

        $send('203.0.113.1')->assertOk();
        $send('203.0.113.2')->assertOk();

        $send('203.0.113.3')->assertOk();
        $send('203.0.113.4')->assertTooManyRequests()->assertHeader('Retry-After', 59 * 60);
        $this->travel(1)->hours();
        $send('203.0.113.3')->assertTooManyRequests();
        $send('203.0.113.4')->assertOk();
    }

    /**
     * A slow delivery must not let a second address have the hour's code as well.
     */
    public function test_the_hourly_code_is_counted_before_it_is_delivered(): void
    {
        config(['magic-starter.otp.max_sends_per_day' => 1]);
        $this->requestCode(['phone' => self::PHONE], '203.0.113.1')->assertOk();
        $this->travel(31)->seconds();
        $this->app->instance(SendsOtpCodes::class, new class(function (): void {
            $this->travel(31)->seconds();
            $this->requestCode(['phone' => self::PHONE], '203.0.113.3')->assertTooManyRequests();
        }) implements SendsOtpCodes
        {

            public function __construct(private Closure $whileSending) {}

            public function send(string $phone, string $code): void
            {
                ($this->whileSending)();
            }
        });

        $this->requestCode(['phone' => self::PHONE], '203.0.113.2')->assertOk();
    }

    /**
     * A code nobody was sent costs none of the day, but the wait between two stays.
     */
    public function test_a_code_the_sender_failed_to_send_costs_none_of_the_day(): void
    {
        config(['magic-starter.otp.max_sends_per_day' => 1]);
        $this->app->instance(SendsOtpCodes::class, new class implements SendsOtpCodes
        {
            public function send(string $phone, string $code): void
            {
                throw new RuntimeException('The gateway is down.');
            }
        });

        $this->requestCode(['phone' => self::PHONE], '203.0.113.1')->assertInternalServerError();

        $this->app->instance(SendsOtpCodes::class, $this->outbox);
        $this->requestCode(['phone' => self::PHONE], '203.0.113.1')->assertTooManyRequests();
        $this->travel(31)->seconds();
        $this->requestCode(['phone' => self::PHONE], '203.0.113.1')->assertOk();
        $this->travel(1)->hours();
        $this->requestCode(['phone' => self::PHONE], '203.0.113.1')->assertTooManyRequests();
    }

    /**
     * A gateway may deliver a code and time out after it, so only a few failures a day are taken back.
     */
    public function test_a_sixth_failed_code_of_a_day_is_counted(): void
    {
        config(['magic-starter.otp.max_sends_per_day' => 1]);
        $this->app->instance(SendsOtpCodes::class, new class implements SendsOtpCodes
        {
            public function send(string $phone, string $code): void
            {
                throw new RuntimeException('The gateway timed out.');
            }
        });

        foreach (range(1, 6) as $ignored) {
            $this->requestCode(['phone' => self::PHONE], '203.0.113.1')->assertInternalServerError();
            $this->travel(20)->minutes();
        }

        $this->requestCode(['phone' => self::PHONE], '203.0.113.1')->assertTooManyRequests();
        $this->travel(1)->days();
        $this->requestCode(['phone' => self::PHONE], '203.0.113.1')->assertInternalServerError();
    }

    /**
     * Whoever entered a right code reads the recipient's messages, so their
     * address keeps a share of its own for thirty days.
     */
    #[DataProvider('recipients')]
    public function test_an_address_that_entered_a_right_code_keeps_its_own_share(
        string $field,
        string $recipient,
    ): void {
        config(['magic-starter.otp.max_sends_per_day' => 4]);
        $this->makeUser(['email_verified_at' => now(), 'phone' => self::PHONE]);
        $this->requestCode([$field => $recipient], '203.0.113.1')->assertOk();
        $this->submitCode(
            [$field => $recipient, 'code' => $this->outbox->codes[$recipient]],
            address: '203.0.113.1',
        )->assertOk();
        $this->travel(28)->days();

        $this->spendTheDay($field, $recipient);

        // Its half of the day, and no more; a stranger gets nothing.
        $this->requestCode([$field => $recipient], '203.0.113.1')->assertOk();
        $this->travel(10)->minutes();
        $this->requestCode([$field => $recipient], '203.0.113.1')->assertOk();
        $this->travel(10)->minutes();
        $this->requestCode([$field => $recipient], '203.0.113.1')->assertTooManyRequests();
        $this->requestCode([$field => $recipient], '203.0.113.9')->assertTooManyRequests();
    }

    public function test_the_share_of_an_address_ends_after_thirty_days_and_a_wrong_code_earns_none(): void
    {
        config(['magic-starter.otp.max_sends_per_day' => 4]);
        $this->makeUser(['email_verified_at' => now()]);
        $this->requestCode(['email' => self::EMAIL], '203.0.113.1')->assertOk();
        $code = $this->outbox->codes[self::EMAIL];
        $this->submitCode(['email' => self::EMAIL, 'code' => $this->wrong($code)], address: '203.0.113.2')
            ->assertUnauthorized();
        $this->submitCode(['email' => self::EMAIL, 'code' => $code], address: '203.0.113.1')->assertOk();

        $this->travel(1)->days();
        $this->spendTheDay('email', self::EMAIL);
        $this->requestCode(['email' => self::EMAIL], '203.0.113.2')->assertTooManyRequests();

        $this->travel(30)->days();
        $this->spendTheDay('email', self::EMAIL);
        $this->requestCode(['email' => self::EMAIL], '203.0.113.1')->assertTooManyRequests();
    }

    /**
     * A number nobody proved may be somebody else's, so an account buys no sends to it.
     */
    public function test_an_account_has_no_sends_of_its_own_to_its_phone(): void
    {
        $user = $this->makeUser(['email' => null, 'password' => null, 'phone' => self::PHONE]);

        $this->requestCode(['phone' => self::PHONE])->assertOk();
        $this->requestCode(['phone' => self::PHONE], headers: $this->bearer($user))->assertTooManyRequests();
    }

    /**
     * Whoever is signed in confirms their identity with a code to their own
     * verified address, whatever was sent to it from elsewhere.
     */
    public function test_a_signed_in_account_has_its_own_sends_to_its_own_address(): void
    {
        config(['magic-starter.otp.max_sends_per_day' => 2]);
        $user = $this->makeUser(['password' => null, 'email_verified_at' => now()]);
        $headers = $this->bearer($user);
        $payload = ['email' => 'Ada@example.com'];

        foreach (range(1, 3) as $ignored) {
            $this->requestCode($payload)->assertOk();
            $this->travel(31)->seconds();
        }

        $this->requestCode($payload)->assertTooManyRequests();
        $this->requestCode($payload, headers: $headers)->assertOk();

        // The account's own codes are limited too, one session's to half of them.
        $this->requestCode($payload, headers: $headers)->assertTooManyRequests();
        $this->travel(1)->hours();
        $this->requestCode($payload, headers: $headers)->assertTooManyRequests();
    }

    /**
     * Only the address the account confirms with is its own, so a session buys no sends to anybody else.
     */
    public function test_a_session_opens_no_second_budget_for_another_recipient(): void
    {
        $headers = $this->bearer($this->makeUser(['password' => null, 'email_verified_at' => now()]));

        $this->requestCode(['email' => 'grace@example.com'])->assertOk();
        $this->requestCode(['email' => 'grace@example.com'], headers: $headers)->assertTooManyRequests();
    }

    public function test_one_address_gets_half_of_a_recipients_day(): void
    {
        config(['magic-starter.otp.max_sends_per_day' => 3]);

        foreach (range(1, 2) as $ignored) {
            $this->requestCode(['email' => self::EMAIL], address: '203.0.113.7')->assertOk();
            $this->travel(1)->hours();
        }

        $this->requestCode(['email' => self::EMAIL], address: '203.0.113.7')->assertTooManyRequests();
        $this->requestCode(['email' => self::EMAIL])->assertOk();
    }

    public function test_a_config_from_before_the_day_limit_gets_twenty(): void
    {
        $otp = config('magic-starter.otp');
        unset($otp['max_sends_per_day']);
        config(['magic-starter.otp' => $otp]);

        foreach (range(1, 20) as $send) {
            $this->requestCode(['email' => self::EMAIL], '203.0.113.' . $send % 2)->assertOk();
            $this->travel(20)->minutes();
        }

        $this->requestCode(['email' => self::EMAIL], '203.0.113.1')->assertTooManyRequests();
    }

    public function test_the_case_of_an_email_opens_no_second_send_budget(): void
    {
        $this->requestCode(['email' => self::EMAIL])->assertOk();

        $this->requestCode(['email' => 'ADA@EXAMPLE.COM'])->assertTooManyRequests();
    }

    /**
     * The phone channel alone ignores an email sent beside the phone, as it did
     * before the email channel existed, so the email must not name the bucket.
     */
    public function test_an_ignored_email_opens_no_second_send_budget(): void
    {
        config(['magic-starter.features' => [Features::phoneOtp()]]);

        $this->requestCode(['phone' => self::PHONE, 'email' => 'one@example.com'])->assertOk();

        $this->requestCode(['phone' => self::PHONE, 'email' => 'two@example.com'])->assertTooManyRequests();
    }

    public function test_another_recipient_has_its_own_send_budget(): void
    {
        $this->requestCode(['email' => self::EMAIL])->assertOk();

        $this->requestCode(['email' => 'grace@example.com'])->assertOk();
    }

    public function test_the_send_limits_follow_the_config(): void
    {
        config([
            'magic-starter.otp.max_sends' => 2,
            'magic-starter.otp.send_window_minutes' => 60,
            'magic-starter.otp.resend_seconds' => 5,
        ]);
        $this->freezeSecond();

        foreach (range(1, 2) as $ignored) {
            $this->requestCode(['phone' => self::PHONE])->assertOk();
            $this->travel(6)->seconds();
        }

        $this->requestCode(['phone' => self::PHONE])
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', 60 * 60 - 12);
    }

    /**
     * The field is part of the budget's name, so a request that is refused on
     * the phone channel cannot make an email address wait.
     */
    public function test_an_address_sent_as_a_phone_spends_no_send_of_that_address(): void
    {
        $this->requestCode(['phone' => self::EMAIL])->assertUnprocessable();

        $this->requestCode(['email' => self::EMAIL])->assertOk();
    }

    public function test_the_right_code_still_works_after_a_wrong_guess(): void
    {
        $this->makeUser([
            'email_verified_at' => now(),
        ]);
        $this->requestCode(['email' => self::EMAIL])->assertOk();
        $code = $this->outbox->codes[self::EMAIL];

        $this->submitCode(['email' => self::EMAIL, 'code' => $this->wrong($code)])
            ->assertUnauthorized()
            ->assertExactJson([
                'message' => 'Invalid or expired OTP',
            ]);
        $this->submitCode(['email' => self::EMAIL, 'code' => $code])->assertOk();
    }

    public function test_ten_wrong_guesses_from_ten_addresses_kill_the_code(): void
    {
        $this->makeUser([
            'email_verified_at' => now(),
        ]);
        $this->requestCode(['email' => self::EMAIL])->assertOk();
        $code = $this->outbox->codes[self::EMAIL];

        foreach (range(1, 10) as $ignored) {
            $this->submitCode(['email' => self::EMAIL, 'code' => $this->wrong($code)])->assertUnauthorized();
        }

        $this->submitCode(['email' => self::EMAIL, 'code' => $code])->assertUnauthorized();

        // A fresh code starts with fresh guesses.
        $this->travel(31)->seconds();
        $this->requestCode(['email' => self::EMAIL])->assertOk();
        $this->submitCode(['email' => self::EMAIL, 'code' => $this->outbox->codes[self::EMAIL]])->assertOk();
    }

    public function test_a_code_works_once(): void
    {
        $this->makeUser([
            'email_verified_at' => now(),
        ]);
        $this->requestCode(['email' => self::EMAIL])->assertOk();
        $payload = [
            'email' => self::EMAIL,
            'code' => $this->outbox->codes[self::EMAIL],
        ];

        $this->submitCode($payload)->assertOk();
        $this->submitCode($payload)->assertUnauthorized();
    }

    public function test_a_code_expires_after_five_minutes(): void
    {
        $this->makeUser([
            'email_verified_at' => now(),
        ]);
        $this->requestCode(['email' => self::EMAIL])->assertOk();

        $this->travel(301)->seconds();

        $this->submitCode(['email' => self::EMAIL, 'code' => $this->outbox->codes[self::EMAIL]])->assertUnauthorized();
    }

    // Hosts

    public function test_a_bound_verifier_receives_the_recipient_first(): void
    {
        $this->makeUser([
            'phone' => self::PHONE,
        ]);
        $this->app->bind(VerifiesOtpCodes::class, fn (): VerifiesOtpCodes => new class implements VerifiesOtpCodes
        {
            public function verify(string $phone, string $code): bool
            {
                return $phone === '+14155552671' && $code === '999999';
            }
        });

        $this->submitCode(['phone' => self::PHONE, 'code' => '999999'])->assertOk();
        $this->submitCode(['phone' => self::PHONE, 'code' => '111111'])->assertUnauthorized();
    }

    public function test_an_email_code_never_reaches_the_phone_sender_or_the_log(): void
    {
        $this->app->bind(SendsOtpCodes::class, fn () => $this->fail('An email went to the SMS sender.'));
        $this->app->bind(SendsEmailOtpCodes::class, SendEmailOtpCode::class);
        Notification::fake();
        Log::spy();

        $this->requestCode(['email' => self::EMAIL])->assertOk();

        Notification::assertSentOnDemand(EmailOtpNotification::class);
        Log::shouldNotHaveReceived('info');
        Log::shouldNotHaveReceived('debug');
        Log::shouldNotHaveReceived('log');
    }

    // Confirming identity with a code

    /**
     * @param  array<string, mixed>  $attributes
     */
    #[DataProvider('codeRecipients')]
    public function test_a_code_confirms_a_password_less_account_once(array $attributes, string $channel): void
    {
        $user = $this->makeUser(['password' => null, ...$attributes]);
        $headers = $this->bearer($user);
        $address = $channel === 'email' ? self::EMAIL : self::PHONE;

        $this->getJson('/auth/user', $headers)->assertJsonPath('data.identity_code_channel', $channel);
        $this->requestCode([$channel => $user->getAttribute($channel)])->assertOk();

        $token = $this->confirmIdentity($this->outbox->codes[$address], $headers)
            ->assertOk()
            ->json('data.confirmation_token');

        $set = [
            'password' => 'New-Password-123',
            'password_confirmation' => 'New-Password-123',
        ];
        $this->postJson('/user/password/set', $set, $headers)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'step_up_required');
        $this->postJson('/user/password/set', [...$set, 'confirmation_token' => $token], $headers)->assertOk();

        $this->assertTrue(Hash::check('New-Password-123', (string) $user->refresh()->password));
        $this->confirmIdentity($this->outbox->codes[$address], $headers)->assertUnprocessable();
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function codeRecipients(): array
    {
        return [
            'a verified email' => [
                ['email' => 'Ada@example.com', 'email_verified_at' => '2026-12-01 00:00:00', 'phone' => self::PHONE],
                'email',
            ],
            'a phone' => [
                ['email' => null, 'phone' => self::PHONE],
                'phone',
            ],
        ];
    }

    public function test_a_wrong_code_confirms_nothing_and_keeps_the_session(): void
    {
        $user = $this->makeUser(['password' => null, 'email_verified_at' => now()]);
        $headers = $this->bearer($user);
        $this->requestCode(['email' => self::EMAIL])->assertOk();

        $this->confirmIdentity($this->wrong($this->outbox->codes[self::EMAIL]), $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');
        $this->getJson('/auth/user', $headers)->assertOk();
    }

    /**
     * A code proves nothing for an account that confirms another way, or on an
     * address anybody holding the session could have typed in.
     *
     * @param  array<string, mixed>  $attributes
     */
    #[DataProvider('accountsWithoutACodeChannel')]
    public function test_an_account_with_another_proof_or_an_unproven_address_cannot_use_a_code(array $attributes): void
    {
        $user = $this->makeUser(['password' => null, 'email_verified_at' => now(), ...$attributes]);
        $headers = $this->bearer($user);

        $this->getJson('/auth/user', $headers)->assertJsonPath('data.identity_code_channel', null);
        $this->requestCode(['email' => self::EMAIL])->assertOk();

        $this->confirmIdentity($this->outbox->codes[self::EMAIL], $headers)
            ->assertUnprocessable()
            ->assertJsonMissingPath('data');
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function accountsWithoutACodeChannel(): array
    {
        return [
            'a password' => [['password' => 'hashed-secret']],
            'a guest' => [['is_guest' => true]],
            'a confirmed second factor' => [[
                'two_factor_secret' => 'secret',
                'two_factor_confirmed_at' => '2026-12-01 00:00:00',
            ]],
            'an unverified email' => [['email_verified_at' => null]],
        ];
    }

    /**
     * The default sender only writes a log line, so nobody would ever get the code.
     */
    public function test_a_phone_is_no_channel_while_no_sender_is_bound(): void
    {
        $user = $this->makeUser(['password' => null, 'phone' => self::PHONE]);
        $headers = $this->bearer($user);
        $this->getJson('/auth/user', $headers)->assertJsonPath('data.identity_code_channel', 'phone');

        $this->app->bind(SendsOtpCodes::class, LogOtpProvider::class);

        $this->getJson('/auth/user', $headers)->assertJsonPath('data.identity_code_channel', null);
        $this->confirmIdentity('123456', $headers)
            ->assertUnprocessable()
            ->assertJsonPath('errors.code.0', __('magic-starter::social.step_up_required'));
    }

    public function test_guesses_are_limited_per_account(): void
    {
        $user = $this->makeUser(['password' => null, 'email_verified_at' => now()]);
        $headers = $this->bearer($user);
        $this->requestCode(['email' => self::EMAIL])->assertOk();
        $wrong = $this->wrong($this->outbox->codes[self::EMAIL]);

        for ($guess = 0; $guess < 5; $guess++) {
            $this->confirmIdentity($wrong, $headers)->assertUnprocessable();
        }

        $this->confirmIdentity($wrong, $headers)->assertTooManyRequests();
    }

    /**
     * @return list<string>
     */
    private function features(): array
    {
        return [
            Features::phoneOtp(),
            Features::emailOtp(),
            Features::extendedProfile(),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers
     */
    private function requestCode(array $payload, ?string $address = null, array $headers = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->fromAddress($address)->postJson('/auth/otp/send', $payload, $headers);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers
     */
    private function submitCode(array $payload, array $headers = [], ?string $address = null): TestResponse
    {
        return $this->fromAddress($address)->postJson('/auth/otp/verify', $payload, $headers);
    }

    /**
     * Guess once before any code, then six times at each of two codes, and
     * return what every answer shows of the count.
     *
     * @return list<array{status: int, remaining: string|null, retry: string|null, body: string|false}>
     */
    private function guessThroughTwoCodes(string $email, string $address): array
    {
        $guess = fn (string $code): TestResponse => $this->submitCode(
            ['email' => $email, 'code' => $code],
            address: $address,
        );
        $answers = [$guess('000000')];

        foreach (range(1, 2) as $ignored) {
            $answers[] = $this->requestCode(['email' => $email], $address);
            $wrong = $this->wrong($this->outbox->codes[$email]);

            foreach (range(1, 6) as $alsoIgnored) {
                $answers[] = $guess($wrong);
            }

            $this->travel(31)->seconds();
        }

        return array_map(
            static fn (TestResponse $answer): array => [
                'status' => $answer->status(),
                'remaining' => $answer->headers->get('X-RateLimit-Remaining'),
                'retry' => $answer->headers->get('Retry-After'),
                'body' => $answer->status() === 429 ? '' : $answer->getContent(),
            ],
            $answers,
        );
    }

    /**
     * Send the next request from the given address, or from one not used yet.
     */
    private function fromAddress(?string $address = null): static
    {
        return $this->withServerVariables([
            'REMOTE_ADDR' => $address ?? '198.51.100.' . ++$this->address,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function bearer(OtpSignInTestUser $user): array
    {
        return [
            'Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken,
        ];
    }

    /**
     * Use up a day of four codes and the hourly one after it from other addresses.
     */
    private function spendTheDay(string $field, string $recipient): void
    {
        foreach (['203.0.113.51', '203.0.113.51', '203.0.113.52', '203.0.113.52', '203.0.113.53'] as $address) {
            $this->requestCode([$field => $recipient], $address)->assertOk();
            $this->travel(4)->minutes();
        }
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function confirmIdentity(string $code, array $headers): TestResponse
    {
        return $this->fromAddress()->postJson('/user/confirm-identity', ['code' => $code], $headers);
    }

    private function wrong(string $code): string
    {
        return $code === '000000' ? '111111' : '000000';
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeUser(array $attributes = []): OtpSignInTestUser
    {
        return OtpSignInTestUser::query()->forceCreate([
            'name' => 'Ada',
            'email' => self::EMAIL,
            'password' => Hash::make('Old-Password-123'),
            ...$attributes,
        ]);
    }

    private function socialAccountsTable(): void
    {
        $migration = require __DIR__ . '/../../../database/migrations/create_social_accounts_table.php';
        $migration->up();
    }

    private function link(OtpSignInTestUser $user, bool $confirmed): void
    {
        SocialAccount::query()->forceCreate([
            'user_id' => $user->getKey(),
            'provider' => 'google',
            'provider_user_id' => 'g-1',
            'email_at_link' => self::EMAIL,
            'owner_confirmed' => $confirmed,
        ]);
    }
}

/**
 * Records the last code each recipient was sent.
 */
final class OtpSignInTestOutbox implements SendsOtpCodes
{
    /** @var array<string, string> */
    public array $codes = [];

    public function send(string $phone, string $code): void
    {
        $this->codes[$phone] = $code;
    }
}

/**
 * @property string $id
 * @property string $name
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $password
 * @property string|null $remember_token
 * @property string $locale
 * @property string $timezone
 * @property \Illuminate\Support\Carbon|null $email_verified_at
 */
final class OtpSignInTestUser extends Authenticatable implements MustVerifyEmail
{
    use HasApiTokens;
    use HasGuestSupport;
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

/**
 * A user model that does not implement `MustVerifyEmail`.
 */
final class OtpSignInTestPlainUser extends Authenticatable
{
    use HasApiTokens;
    use HasUuids;

    protected $table = 'users';

    protected $guarded = [];
}
