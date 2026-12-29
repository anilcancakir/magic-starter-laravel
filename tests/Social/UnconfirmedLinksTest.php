<?php

namespace AnilcanCakir\MagicStarter\Tests\Social;

use AnilcanCakir\MagicStarter\Contracts\ConnectsSocialAccounts;
use AnilcanCakir\MagicStarter\Contracts\CreatesUsersFromProvider;
use AnilcanCakir\MagicStarter\Contracts\ResolvesSocialUsers;
use AnilcanCakir\MagicStarter\Enums\DeviceCodeStatus;
use AnilcanCakir\MagicStarter\Events\UnverifiedAccountClaimed;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Http\Controllers\EmailVerificationController;
use AnilcanCakir\MagicStarter\Http\Controllers\PasswordResetController;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Models\SocialAccount;
use AnilcanCakir\MagicStarter\Social\AppleProviderFactory;
use AnilcanCakir\MagicStarter\Social\SocialSignInRefused;
use AnilcanCakir\MagicStarter\Social\UnconfirmedLinks;
use AnilcanCakir\MagicStarter\Social\VerifiedIdentity;
use AnilcanCakir\MagicStarter\Tests\Support\ReportsPush;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use AnilcanCakir\MagicStarter\Traits\HasSocialAccounts;
use AnilcanCakir\MagicStarter\Traits\TwoFactorAuthenticatable;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\SanctumServiceProvider;
use RuntimeException;

/**
 * Locks the repair for an account created from an unverified provider address.
 *
 * Whoever controls the provider identity may hold an account on somebody
 * else's address until the mailbox owner proves control, through a password
 * reset or the verification link. That proof severs every unconfirmed link and
 * signs the account out everywhere, so the identity can no longer sign in as
 * the recovered account; confirmed links and their sessions are left alone.
 */
class UnconfirmedLinksTest extends TestCase
{
    use ReportsPush;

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

        // The Apple refresh token is an encrypted cast, and Testbench ships no key.
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $app['config']->set('magic-starter.features', []);
        $app['config']->set('auth.providers.users.model', UnconfirmedLinksTestUser::class);
        $app['config']->set('magic-starter.models.user', UnconfirmedLinksTestUser::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::useUserModel(UnconfirmedLinksTestUser::class);
        Notification::fake();

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique()->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('password_reset_tokens', function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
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

        $migration = require __DIR__ . '/../../database/migrations/create_social_accounts_table.php';
        $migration->up();

        Route::post('reset-password', [PasswordResetController::class, 'reset']);
        Route::get('email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
            ->middleware('signed')
            ->name('verification.verify');
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();
        parent::tearDown();
    }

    public function test_a_password_reset_severs_the_unconfirmed_link_and_revokes_every_token(): void
    {
        $user = $this->signUpUnverified();
        $user->createToken('attacker-phone');
        $user->createToken('attacker-web');

        $this->resetPassword($user)->assertOk();

        $this->assertSame(0, SocialAccount::query()->count());
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
        $this->assertSame('social_email_taken', $this->refusalOf(fn () => $this->resolve($this->microsoft()))->code());
    }

    public function test_email_verification_severs_the_unconfirmed_link_and_revokes_every_token(): void
    {
        $user = $this->signUpUnverified();
        $user->createToken('attacker-phone');
        $this->reportsPush($user);

        $this->getJson($this->verificationUrl($user))->assertOk();

        $this->assertNotNull($user->fresh()?->email_verified_at);
        $this->assertSame(0, SocialAccount::query()->count());
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
        $this->assertSame(0, DB::table('push_devices')->count());
        $this->assertSame('social_email_taken', $this->refusalOf(fn () => $this->resolve($this->microsoft()))->code());
    }

    /**
     * Whoever signed up through the unverified identity could otherwise drop
     * that link and connect a fresh one, which would count as confirmed because
     * no unconfirmed link was left. While the address is unverified, every new
     * link is provisional.
     */
    public function test_a_link_added_while_the_address_is_unverified_is_severed_on_verification(): void
    {
        $user = $this->signUpUnverified();
        SocialAccount::query()->delete();

        $link = app(ConnectsSocialAccounts::class)->connect($user, new VerifiedIdentity(
            provider: 'google',
            providerUserId: 'attacker-google',
            email: 'attacker@example.net',
            emailVerified: true,
        ));

        $this->assertFalse($link->owner_confirmed);

        $this->getJson($this->verificationUrl($user))->assertOk();

        $this->assertSame(0, SocialAccount::query()->count());
    }

    public function test_a_confirmed_link_survives_a_password_reset_that_signs_every_device_out(): void
    {
        $user = $this->makeUser();
        $user->markEmailAsVerified();
        $this->link($user, 'google', 'g-1', true);
        $user->createToken('owner-phone');

        $this->resetPassword($user)->assertOk();

        $this->assertSame('g-1', SocialAccount::query()->sole()->provider_user_id);
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
    }

    /**
     * A link confirmed under an earlier address says nothing about the address the account holds now.
     */
    public function test_a_password_reset_of_an_unproven_address_removes_every_link(): void
    {
        $user = $this->makeUser();
        $this->link($user, 'google', 'g-1', true);
        $this->link($user, 'microsoft', 'm-1', false);

        $this->resetPassword($user)->assertOk();

        $this->assertSame(0, SocialAccount::query()->count());
    }

    /**
     * The links go with the new password, not after the application's listeners.
     */
    public function test_a_failing_reset_listener_leaves_no_link_behind(): void
    {
        $user = $this->signUpUnverified();
        Event::listen(PasswordReset::class, fn () => throw new RuntimeException('Listener failed.'));

        $this->resetPassword($user)->assertStatus(500);

        $this->assertSame(0, SocialAccount::query()->count());
    }

    public function test_a_confirmed_link_and_its_tokens_survive_email_verification(): void
    {
        $user = $this->makeUser();
        $this->link($user, 'google', 'g-1', true);
        $user->createToken('owner-phone');

        $this->getJson($this->verificationUrl($user))->assertOk();

        $this->assertSame('g-1', SocialAccount::query()->sole()->provider_user_id);
        $this->assertSame(1, DB::table('personal_access_tokens')->count());
    }

    public function test_only_the_unconfirmed_links_are_severed(): void
    {
        $user = $this->makeUser();
        $this->link($user, 'google', 'g-1', true);
        $this->link($user, 'microsoft', 'm-1', false);

        $severed = $this->app->make(UnconfirmedLinks::class)->sever($user);

        $this->assertSame(1, $severed);
        $this->assertSame('google', SocialAccount::query()->sole()->provider);
    }

    public function test_an_unconfirmed_apple_grant_is_revoked_after_the_unlink_commits(): void
    {
        $this->configureApple();
        $user = $this->makeUser();
        $this->link($user, 'apple', 'a-1', false, [
            'client_id' => 'com.example.app',
            'refresh_token' => 'stored-refresh-token',
        ]);

        $history = [];
        $seen = [];
        $mock = new MockHandler([
            function () use (&$seen): Response {
                $seen = [
                    'level' => DB::transactionLevel(),
                    'links' => DB::table('social_accounts')->count(),
                ];

                return new Response(200);
            },
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $this->app->make(AppleProviderFactory::class)->setHttpClient(new Client(['handler' => $stack]));

        $this->resetPassword($user)->assertOk();

        $this->assertCount(1, $history);
        $this->assertSame('https://appleid.apple.com/auth/revoke', (string) $history[0]['request']->getUri());
        parse_str((string) $history[0]['request']->getBody(), $form);
        $this->assertSame('stored-refresh-token', $form['token']);
        $this->assertSame(
            [
                'level' => 0,
                'links' => 0,
            ],
            $seen,
        );
    }

    /**
     * A provider that vouches for the address proves control of the mailbox as
     * a reset does, so the unverified account is claimed rather than refused:
     * whatever its pre-registrant could still hold (the password, every token,
     * the remember token, an unconfirmed link) goes before the owner signs in.
     */
    public function test_a_provider_verified_sign_in_claims_an_unverified_account(): void
    {
        $user = $this->makeUser();
        $user->forceFill([
            'remember_token' => 'pre-registrant-remember-token',
        ])->save();
        $this->link($user, 'microsoft', 'm-1', false);
        $user->createToken('pre-registrant-phone');

        $resolved = $this->resolve($this->google());

        $this->assertSame($user->getKey(), $resolved->getAuthIdentifier());
        $claimed = $user->fresh();
        $this->assertNull($claimed?->password);
        $this->assertNotNull($claimed?->email_verified_at);
        $this->assertNotSame('pre-registrant-remember-token', $claimed?->remember_token);
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
        $link = SocialAccount::query()->sole();
        $this->assertSame('google', $link->provider);
        $this->assertTrue($link->owner_confirmed);
    }

    public function test_a_claimed_account_answers_the_next_sign_in_through_its_link(): void
    {
        $user = $this->makeUser();
        $this->resolve($this->google());

        $resolved = $this->resolve($this->google());

        $this->assertSame($user->getKey(), $resolved->getAuthIdentifier());
        $this->assertSame(1, SocialAccount::query()->count());
    }

    /**
     * The second sign-in answers through the link the claim wrote, so it hands
     * nothing over and dispatches nothing.
     */
    public function test_a_claim_hands_the_account_to_a_listener_once_every_way_in_is_gone(): void
    {
        $user = $this->makeUser();
        $this->link($user, 'microsoft', 'm-1', false);
        $user->createToken('pre-registrant-phone');
        $seen = [];
        $outside = DB::transactionLevel();
        Event::listen(UnverifiedAccountClaimed::class, function (UnverifiedAccountClaimed $event) use (&$seen): void {
            $row = DB::table('users')->where('id', $event->user->getAuthIdentifier())->sole();
            $seen[] = [
                'via' => $event->via,
                'password' => $row->password,
                'verified' => $row->email_verified_at,
                'links' => DB::table('social_accounts')->count(),
                'tokens' => DB::table('personal_access_tokens')->count(),
                'level' => DB::transactionLevel(),
            ];
        });

        $this->resolve($this->google());
        $this->resolve($this->google());

        $this->assertSame(
            [
                [
                    'via' => 'google',
                    'password' => null,
                    'verified' => null,
                    'links' => 0,
                    'tokens' => 0,
                    'level' => $outside + 1,
                ],
            ],
            $seen,
        );
    }

    /**
     * The provider grants are revoked over the network after the commit, so a
     * claim that rolls back must not have revoked one.
     */
    public function test_a_listener_that_throws_leaves_the_account_as_it_was(): void
    {
        $this->configureApple();
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200)]));
        $stack->push(Middleware::history($history));
        $this->app->make(AppleProviderFactory::class)->setHttpClient(new Client(['handler' => $stack]));
        $user = $this->makeUser();
        $this->link($user, 'apple', 'a-1', false, [
            'client_id' => 'com.example.app',
            'refresh_token' => 'stored-refresh-token',
        ]);
        $user->createToken('pre-registrant-phone');
        $before = DB::table('users')->sole();
        Event::listen(UnverifiedAccountClaimed::class, function (): void {
            throw new RuntimeException('The listener failed.');
        });

        try {
            $this->resolve($this->google());
            $this->fail('The listener failure should have propagated.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The listener failed.', $exception->getMessage());
        }

        $this->assertEquals($before, DB::table('users')->sole());
        $this->assertNotNull($before->password);
        $this->assertNull($before->email_verified_at);
        $this->assertSame(1, DB::table('personal_access_tokens')->count());
        $this->assertSame('a-1', SocialAccount::query()->sole()->provider_user_id);
        $this->assertSame([], $history);
    }

    public function test_a_sign_in_that_claims_nothing_dispatches_no_claim(): void
    {
        Event::fake([
            UnverifiedAccountClaimed::class,
        ]);

        // A new account, whose address its provider did not vouch for.
        $user = $this->signUpUnverified();

        // A settled account refuses an identity it does not know.
        $user->forceFill([
            'email_verified_at' => now(),
        ])->save();
        $this->refusalOf(fn () => $this->resolve($this->google()));

        // A confirmed link refuses the claim, though the address is unverified.
        SocialAccount::query()->update([
            'owner_confirmed' => true,
        ]);
        $user->forceFill([
            'email_verified_at' => null,
        ])->save();
        $this->refusalOf(fn () => $this->resolve($this->google()));

        Event::assertNotDispatched(UnverifiedAccountClaimed::class);
    }

    /**
     * A confirmed link means a provider proved an owner for this account (its
     * address was verified once and has since changed); claiming it would hand
     * that owner's account to another mailbox.
     */
    public function test_an_account_with_a_confirmed_link_is_never_claimed(): void
    {
        $user = $this->makeUser();
        $this->link($user, 'apple', 'a-1', true);
        $user->createToken('owner-phone');

        $refusal = $this->refusalOf(fn () => $this->resolve($this->google()));

        $this->assertSame('social_email_taken', $refusal->code());
        $this->assertNotNull($user->fresh()?->password);
        $this->assertSame(1, DB::table('personal_access_tokens')->count());
        $this->assertSame('apple', SocialAccount::query()->sole()->provider);
    }

    /**
     * MySQL's default collation holds `à` equal to `a`, so the lookup can return
     * an account on an address the provider never vouched for. SQLite compares as
     * the column says, which stands in for it here.
     */
    public function test_an_account_on_a_lookalike_address_is_refused_rather_than_claimed(): void
    {
        DB::connection()->getPdo()->sqliteCreateCollation(
            'accent_blind',
            fn (string $a, string $b): int => strcmp(str_replace('à', 'a', $a), str_replace('à', 'a', $b)),
        );
        Schema::table('users', function (Blueprint $table): void {
            $table->string('email')->nullable()->collation('accent_blind')->change();
        });
        $user = $this->makeUser();
        $user->forceFill([
            'email' => str_replace('a', 'à', (string) $user->email),
        ])->save();
        $user->createToken('owner-phone');

        $refusal = $this->refusalOf(fn () => $this->resolve($this->google()));

        $this->assertSame('social_email_taken', $refusal->code());
        $this->assertNotNull($user->fresh()?->password);
        $this->assertNull($user->fresh()?->email_verified_at);
        $this->assertSame(1, DB::table('personal_access_tokens')->count());
        $this->assertSame(0, SocialAccount::query()->count());
    }

    public function test_an_address_changed_while_the_claim_waited_on_the_lock_is_refused(): void
    {
        $user = $this->makeUser();
        $this->afterFirstRead(function () use ($user): void {
            DB::table('users')->where('id', $user->getKey())->update([
                'email' => 'elsewhere@example.com',
            ]);
        });

        $refusal = $this->refusalOf(fn () => $this->resolve($this->google()));

        $this->assertSame('social_email_taken', $refusal->code());
        $this->assertNotNull($user->fresh()?->password);
        $this->assertNull($user->fresh()?->email_verified_at);
    }

    /**
     * An OTP sign-in finds the account by its phone, so a phone the
     * pre-registrant set would sign them back in after the claim.
     */
    public function test_a_claim_removes_the_phone_when_phone_sign_in_is_on(): void
    {
        config([
            'magic-starter.features' => [
                Features::phoneOtp(),
            ],
        ]);
        Schema::table('users', function (Blueprint $table): void {
            $table->string('phone')->nullable();
        });
        $user = $this->makeUser();
        $user->forceFill([
            'phone' => '+905550000000',
        ])->save();

        $this->resolve($this->google());

        $this->assertNull(DB::table('users')->sole()->phone);
    }

    /**
     * A device code the pre-registrant approved before the claim would mint
     * a token for the claimed account once exchanged.
     */
    public function test_a_claim_deletes_an_approved_device_code_when_device_sign_in_is_on(): void
    {
        config([
            'magic-starter.features' => [
                Features::deviceCode(),
            ],
        ]);
        (require __DIR__ . '/../../database/migrations/create_device_codes_table.php')->up();
        $user = $this->makeUser();
        foreach ([DeviceCodeStatus::APPROVED, DeviceCodeStatus::CONSUMED] as $index => $status) {
            DB::table('device_codes')->insert([
                'id' => (string) Str::uuid(),
                'user_code' => 'BCDFGHJ' . $index,
                'device_code_hash' => str_repeat((string) $index, 64),
                'status' => $status->value,
                'user_id' => $user->getKey(),
                'interval' => 5,
                'expires_at' => now()->addMinutes(10),
            ]);
        }

        $this->resolve($this->google());

        $this->assertSame(
            [
                DeviceCodeStatus::CONSUMED->value,
            ],
            DB::table('device_codes')->pluck('status')->all(),
        );
    }

    /**
     * A confirmed second factor is never skipped by choosing another way in,
     * and a password reset still meets the challenge, so an account guarded by
     * one is refused rather than claimed.
     */
    public function test_an_account_with_confirmed_two_factor_authentication_is_never_claimed(): void
    {
        config([
            'magic-starter.features' => [
                Features::twoFactorAuthentication(),
            ],
        ]);
        Schema::table('users', function (Blueprint $table): void {
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
        });
        MagicStarter::useUserModel(UnconfirmedLinksTwoFactorUser::class);
        $user = UnconfirmedLinksTwoFactorUser::query()->forceCreate([
            'name' => 'Owner',
            'email' => 'owner@example.com',
            'password' => Hash::make('Old-Password-123'),
            'two_factor_secret' => 'secret',
            'two_factor_confirmed_at' => now(),
        ]);

        $refusal = $this->refusalOf(fn () => $this->resolve($this->google()));

        $this->assertSame('social_email_taken', $refusal->code());
        $this->assertNotNull($user->fresh()?->password);
        $this->assertNotNull($user->fresh()?->two_factor_confirmed_at);
        $this->assertNull($user->fresh()?->email_verified_at);
        $this->assertSame(0, SocialAccount::query()->count());
    }

    /**
     * The pre-registrant may have linked their own account of the very
     * provider the owner signs in with; that provisional link must not hold
     * the provider's one slot and refuse the owner with `social_account_taken`.
     */
    public function test_a_provisional_link_of_the_same_provider_does_not_block_the_claim(): void
    {
        $user = $this->makeUser();
        $this->link($user, 'google', 'g-pre-registrant', false);

        $resolved = $this->resolve($this->google());

        $this->assertSame($user->getKey(), $resolved->getAuthIdentifier());
        $this->assertSame('g-owner', SocialAccount::query()->sole()->provider_user_id);
    }

    /**
     * A password registration can take the address between the resolver's
     * empty read and its create; the address it now holds is unverified, so
     * the identity claims it rather than failing on the unique index.
     */
    public function test_a_password_registration_that_wins_the_race_is_claimed(): void
    {
        $this->app->bind(CreatesUsersFromProvider::class, fn (): CreatesUsersFromProvider => new class implements CreatesUsersFromProvider
        {
            public function create(VerifiedIdentity $identity, Request $request): AuthenticatableContract
            {
                UnconfirmedLinksTestUser::query()->forceCreate([
                    'name' => 'Racer',
                    'email' => 'owner@example.com',
                    'password' => Hash::make('Racer-Password-123'),
                ]);

                throw new UniqueConstraintViolationException('sqlite', 'insert into users', [], new RuntimeException('UNIQUE'));
            }
        });

        $resolved = $this->resolve($this->google());

        $this->assertSame(UnconfirmedLinksTestUser::query()->sole()->getKey(), $resolved->getAuthIdentifier());
        $this->assertNull(UnconfirmedLinksTestUser::query()->sole()->password);
        $this->assertSame('g-owner', SocialAccount::query()->sole()->provider_user_id);
    }

    /**
     * A double-submitted sign-in waits on the lock while the first claims the
     * account for the same identity; it answers through that link, not 409.
     */
    public function test_a_sign_in_that_waited_on_a_claim_of_its_own_identity_answers_through_the_link(): void
    {
        $user = $this->makeUser();
        $this->afterFirstRead(function () use ($user): void {
            DB::table('users')->where('id', $user->getKey())->update([
                'email_verified_at' => now(),
            ]);
            $this->link($user, 'google', 'g-owner', true);
        });

        $resolved = $this->resolve($this->google());

        $this->assertSame($user->getKey(), $resolved->getAuthIdentifier());
        $this->assertNotNull($user->fresh()?->password);
    }

    public function test_an_account_verified_while_the_claim_waited_on_the_lock_is_refused(): void
    {
        $user = $this->makeUser();
        $this->afterFirstRead(function () use ($user): void {
            DB::table('users')->where('id', $user->getKey())->update([
                'email_verified_at' => now(),
            ]);
        });

        $refusal = $this->refusalOf(fn () => $this->resolve($this->google()));

        $this->assertSame('social_email_taken', $refusal->code());
        $this->assertNotNull($user->fresh()?->password);
        $this->assertSame(0, SocialAccount::query()->count());
    }

    /**
     * An exchange that holds an approved device code's row lock mints its
     * token while the claim waits to delete that code. Only a token delete
     * that runs after the grant deletes sees that token, so the order is the
     * guarantee: grants first, every token last.
     */
    public function test_a_claim_revokes_the_tokens_after_it_deletes_every_grant_that_mints_one(): void
    {
        config([
            'magic-starter.features' => [
                Features::deviceCode(),
            ],
        ]);
        (require __DIR__ . '/../../database/migrations/create_device_codes_table.php')->up();
        $user = $this->makeUser();
        $this->link($user, 'microsoft', 'm-1', false);
        DB::enableQueryLog();

        $this->resolve($this->google());

        $deletes = collect(DB::getQueryLog())
            ->pluck('query')
            ->filter(fn (string $query): bool => str_starts_with(strtolower($query), 'delete from'))
            ->map(fn (string $query): string => (string) preg_replace('/^delete from "?([a-z_]+)"?.*$/is', '$1', $query))
            ->values()
            ->all();
        $this->assertSame('personal_access_tokens', $deletes[array_key_last($deletes)]);
        $this->assertLessThan(
            array_search('personal_access_tokens', $deletes, true),
            array_search('device_codes', $deletes, true),
        );
        $this->assertLessThan(
            array_search('personal_access_tokens', $deletes, true),
            array_search('social_accounts', $deletes, true),
        );
    }

    public function test_an_identity_the_provider_does_not_vouch_for_never_claims(): void
    {
        $user = $this->makeUser();
        $user->createToken('owner-phone');

        $refusal = $this->refusalOf(fn () => $this->resolve($this->microsoft()));

        $this->assertSame('social_email_taken', $refusal->code());
        $this->assertNotNull($user->fresh()?->password);
        $this->assertNull($user->fresh()?->email_verified_at);
        $this->assertSame(1, DB::table('personal_access_tokens')->count());
        $this->assertSame(0, SocialAccount::query()->count());
    }

    public function test_a_verified_account_is_never_claimed(): void
    {
        $user = $this->makeUser();
        $user->forceFill([
            'email_verified_at' => now(),
        ])->save();
        $user->createToken('owner-phone');

        $refusal = $this->refusalOf(fn () => $this->resolve($this->google()));

        $this->assertSame('social_email_taken', $refusal->code());
        $this->assertNotNull($user->fresh()?->password);
        $this->assertSame(1, DB::table('personal_access_tokens')->count());
        $this->assertSame(0, SocialAccount::query()->count());
    }

    public function test_sever_is_a_no_op_without_the_social_accounts_table(): void
    {
        Schema::drop('social_accounts');
        $user = $this->makeUser();
        $user->createToken('owner-phone');

        $this->assertSame(0, $this->app->make(UnconfirmedLinks::class)->sever($user));
        $this->assertSame(1, DB::table('personal_access_tokens')->count());
    }

    /**
     * Sign up through an identity whose provider does not vouch for the address.
     */
    private function signUpUnverified(): UnconfirmedLinksTestUser
    {
        $user = $this->resolve($this->microsoft());

        $this->assertInstanceOf(UnconfirmedLinksTestUser::class, $user);
        $this->assertNull($user->email_verified_at);
        $this->assertFalse(SocialAccount::query()->sole()->owner_confirmed);

        return $user;
    }

    private function microsoft(): VerifiedIdentity
    {
        return new VerifiedIdentity(
            provider: 'microsoft',
            providerUserId: 'm-1',
            email: 'owner@example.com',
            emailVerified: false,
            name: 'Attacker',
            tenantId: 't-1',
        );
    }

    /**
     * Run a write once, right after the resolver's unlocked read of the holder.
     *
     * The holder in memory keeps what it read, while the locked read sees the
     * write: a request that committed between the two.
     */
    private function afterFirstRead(callable $write): void
    {
        $ran = false;

        UnconfirmedLinksTestUser::retrieved(function () use (&$ran, $write): void {
            if ($ran) {
                return;
            }

            $ran = true;
            $write();
        });
    }

    private function google(): VerifiedIdentity
    {
        return new VerifiedIdentity(
            provider: 'google',
            providerUserId: 'g-owner',
            email: 'Owner@Example.com',
            emailVerified: true,
            name: 'Owner',
        );
    }

    private function resolve(VerifiedIdentity $identity): AuthenticatableContract
    {
        return $this->app->make(ResolvesSocialUsers::class)->resolve(
            $identity,
            Request::create('/auth/social/' . $identity->provider, 'POST'),
        );
    }

    private function resetPassword(UnconfirmedLinksTestUser $user): TestResponse
    {
        return $this->postJson('reset-password', [
            'token' => Password::broker()->createToken($user),
            'email' => $user->email,
            'password' => 'Owner-Password-123',
            'password_confirmation' => 'Owner-Password-123',
        ]);
    }

    private function verificationUrl(UnconfirmedLinksTestUser $user): string
    {
        return URL::temporarySignedRoute('verification.verify', now()->addHour(), [
            'id' => $user->getKey(),
            'hash' => sha1((string) $user->email),
        ]);
    }

    /**
     * Run a call that must refuse, and hand back the refusal for inspection.
     */
    private function refusalOf(callable $call): SocialSignInRefused
    {
        try {
            $call();
        } catch (SocialSignInRefused $refusal) {
            return $refusal;
        }

        $this->fail('Expected a SocialSignInRefused, but the call returned.');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function link(
        UnconfirmedLinksTestUser $user,
        string $provider,
        string $providerUserId,
        bool $ownerConfirmed,
        array $attributes = [],
    ): SocialAccount {
        return SocialAccount::query()->create([
            'user_id' => $user->getKey(),
            'provider' => $provider,
            'provider_user_id' => $providerUserId,
            'owner_confirmed' => $ownerConfirmed,
            ...$attributes,
        ]);
    }

    private function makeUser(): UnconfirmedLinksTestUser
    {
        return UnconfirmedLinksTestUser::query()->forceCreate([
            'name' => 'Owner',
            'email' => 'owner@example.com',
            'password' => Hash::make('Old-Password-123'),
        ]);
    }

    private function configureApple(): void
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        openssl_pkey_export($key, $privatePem);

        config([
            'magic-starter.social.apple' => [
                'team_id' => 'TEAM123456',
                'key_id' => 'KEY1234567',
                'private_key' => $privatePem,
                'bundle_id' => 'com.example.app',
                'services_id' => 'com.example.web',
            ],
        ]);
    }
}

/**
 * @property string $id
 * @property string|null $email
 * @property \Illuminate\Support\Carbon|null $email_verified_at
 */
class UnconfirmedLinksTestUser extends Authenticatable implements MustVerifyEmail
{
    use HasApiTokens;
    use HasSocialAccounts;
    use HasUuids;

    protected $table = 'users';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
        ];
    }
}

/**
 * The test user with the package's two-factor columns read through its trait.
 */
class UnconfirmedLinksTwoFactorUser extends UnconfirmedLinksTestUser
{
    use TwoFactorAuthenticatable;
}
