<?php

namespace AnilcanCakir\MagicStarter\Tests\Http;

use AnilcanCakir\MagicStarter\Events\GuestConverted;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Models\NewsletterSubscriber;
use AnilcanCakir\MagicStarter\Models\PersonalAccessToken;
use AnilcanCakir\MagicStarter\Notifications\EmailAddressInUseNotification;
use AnilcanCakir\MagicStarter\Notifications\PendingEmailNotification;
use AnilcanCakir\MagicStarter\Notifications\VerifyEmailNotification;
use AnilcanCakir\MagicStarter\Social\StepUpConfirmations;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use AnilcanCakir\MagicStarter\Support\TwoFactorAuthenticationProvider;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteUser;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use AnilcanCakir\MagicStarter\Traits\HasGuestSupport;
use AnilcanCakir\MagicStarter\Traits\HasProfilePhoto;
use AnilcanCakir\MagicStarter\Traits\HasSocialAccounts;
use AnilcanCakir\MagicStarter\Traits\MustVerifyEmail as VerifiesEmail;
use AnilcanCakir\MagicStarter\Traits\TwoFactorAuthenticatable;
use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\SanctumServiceProvider;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * With `pending-email` on, a new address waits beside the old one until its mailbox is proven.
 */
final class PendingEmailTest extends TestCase
{
    private const PASSWORD = 'Password-123';

    private const REFUSAL = [
        'message' => 'This code is invalid or has expired.',
        'code' => 'pending_email_code_invalid',
        'errors' => [
            'code' => [
                'This code is invalid or has expired.',
            ],
        ],
    ];

    /**
     * @var list<string>
     */
    private array $features = [
        'pending-email',
        'email-otp',
        'two-factor-authentication',
        'newsletter-subscription',
    ];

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
        $app['config']->set('auth.providers.users.model', PendingEmailTestUser::class);
        $app['config']->set('magic-starter.models.user', PendingEmailTestUser::class);
        $app['config']->set('magic-starter.profile', [
            'contact_changes_per_hour' => 1000,
            'contact_changes_per_hour_per_ip' => 1000,
            'email_changes_per_address_per_day' => 1000,
        ]);
        $app['config']->set('magic-starter.features', $this->features);
    }

    /**
     * The attribute that names this runs before `defineEnvironment()`, so it only picks the list.
     */
    protected function linkMode(): void
    {
        $this->features = [
            'pending-email',
            'two-factor-authentication',
        ];
    }

    protected function featureOff(): void
    {
        $this->features = [
            'email-otp',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::useUserModel(PendingEmailTestUser::class);
        Notification::fake();
        Model::shouldBeStrict();

        $this->migrate();
    }

    protected function tearDown(): void
    {
        Model::shouldBeStrict(false);
        PendingEmailTestUser::flushEventListeners();
        Model::clearBootedModels();
        MagicStarter::reset();

        parent::tearDown();
    }

    private function migrate(): void
    {
        foreach ([
            'create_users_table',
            'create_personal_access_tokens_table',
            'add_guest_and_phone_fields_to_users_table',
            'add_localization_fields_to_users_table',
            'add_profile_photo_path_to_users_table',
            'add_two_factor_columns_to_users_table',
            'add_deletion_columns_to_users_table',
            'create_social_accounts_table',
            'create_newsletter_subscribers_table',
            'add_consent_to_newsletter_subscribers_table',
            ...Features::hasPendingEmailFeatures() ? ['add_pending_email_to_users_table'] : [],
        ] as $migration) {
            (require __DIR__ . "/../../database/migrations/{$migration}.php")->up();
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->string('phone')->nullable();
        });
    }

    // ------------------------------------------------------------------
    // The request
    // ------------------------------------------------------------------

    public function test_the_old_address_stays_the_sign_in_address_until_the_code_is_entered(): void
    {
        $this->freezeSecond();
        $ada = $this->makeUser('ada@example.com');
        $verifiedAt = $this->row($ada)->email_verified_at;

        $this->save($ada, ['email' => 'New@Example.com', 'password' => self::PASSWORD, 'name' => 'Ada L'])
            ->assertOk()
            ->assertJsonPath('data.email', 'ada@example.com')
            ->assertJsonPath('data.name', 'Ada L')
            ->assertJsonPath('data.pending_email', 'new@example.com')
            ->assertJsonPath('data.pending_email_expires_at', now()->addMinutes(15)->toJSON());

        $row = $this->row($ada);
        $this->assertSame('ada@example.com', $row->email);
        $this->assertSame($verifiedAt, $row->email_verified_at);
        $this->login('ada@example.com')->assertOk();
        $this->login('new@example.com')->assertUnauthorized();
        Notification::assertCount(1);

        $code = $this->code('new@example.com');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertStringNotContainsString($code, (string) $row->pending_email_secret);

        $this->confirm($ada, $code)
            ->assertOk()
            ->assertJsonPath('data.email', 'new@example.com')
            ->assertJsonPath('data.email_verified_at', now()->toJSON())
            ->assertJsonPath('data.pending_email', null)
            ->assertJsonPath('data.pending_email_expires_at', null);

        $row = $this->row($ada);
        $this->assertNull($row->pending_email_secret);
        $this->assertNull($row->pending_email_expires_at);
        $this->assertSame(0, (int) $row->pending_email_guesses);
        $this->login('new@example.com')->assertOk();
        $this->login('ada@example.com')->assertUnauthorized();

        $this->confirm($ada, $code)->assertUnprocessable()->assertExactJson(self::REFUSAL);
    }

    public function test_a_used_address_looks_like_a_free_one(): void
    {
        $this->freezeSecond();
        Notification::swap(new ChannelManager($this->app));
        $this->makeUser('taken@example.com');
        $asked = function (string $email, string $pending): array {
            $user = $this->makeUser($email);
            $token = $user->createToken('test')->plainTextToken;
            Queue::fake();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $response = $this->send($token, 'PUT', '/user/profile', [
                'email' => $pending,
                'password' => self::PASSWORD,
            ]);
            $statements = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();
            Queue::assertPushed(SendQueuedNotifications::class, 1);
            $queued = Queue::pushed(SendQueuedNotifications::class)->sole();
            $this->assertTrue($queued->shouldBeEncrypted);
            $body = $response->json('data');
            unset($body['id'], $body['email'], $body['pending_email']);
            $refusal = $this->send($token, 'POST', '/user/pending-email/confirm', ['code' => '000000']);

            return [
                [
                    $response->getStatusCode(),
                    $body,
                    $this->headers($response),
                    $statements,
                    $refusal->getStatusCode(),
                    $refusal->getContent(),
                    $this->headers($refusal),
                ],
                $queued->notification,
            ];
        };

        [$free, $freeMail] = $asked('ada@example.com', 'free@example.com');
        [$used, $usedMail] = $asked('eve@example.com', 'taken@example.com');

        $this->assertSame(200, $free[0]);
        $this->assertSame(422, $free[4]);
        $this->assertNotEmpty($free[3]);
        $this->assertSame($free, $used);
        $this->assertInstanceOf(PendingEmailNotification::class, $freeMail);
        $this->assertInstanceOf(EmailAddressInUseNotification::class, $usedMail);
    }

    public function test_the_owner_of_a_used_address_is_told_and_no_code_moves_it(): void
    {
        $taken = $this->makeUser('taken@example.com');
        $eve = $this->makeUser('eve@example.com');
        $this->save($eve, ['email' => 'taken@example.com', 'password' => self::PASSWORD])->assertOk();

        Notification::assertSentOnDemand(
            EmailAddressInUseNotification::class,
            fn ($mail, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === 'taken@example.com',
        );
        Notification::assertSentOnDemandTimes(PendingEmailNotification::class, 0);

        // The code of a used address is mailed to nobody, so it is free here until the code is known.
        DB::table('users')->where('id', $taken->getKey())->update(['email' => 'moved@example.com']);
        $this->save($eve, ['email' => 'taken@example.com', 'password' => self::PASSWORD])->assertOk();
        DB::table('users')->where('id', $taken->getKey())->update(['email' => 'taken@example.com']);

        $this->confirm($eve, $this->code('taken@example.com'))->assertUnprocessable()->assertExactJson(self::REFUSAL);
        $this->assertSame('eve@example.com', $this->row($eve)->email);
        $this->assertSame(1, (int) $this->row($eve)->pending_email_guesses);
    }

    #[TestWith([[]])]
    #[TestWith([['password' => 'Wrong-123']])]
    #[TestWith([['password' => ['x']]])]
    #[TestWith([['confirmation_token' => 'token', 'code' => '123456']])]
    public function test_an_account_with_a_password_proves_itself_with_it(array $proof): void
    {
        $ada = $this->makeUser('ada@example.com');

        $this->save($ada, ['email' => 'new@example.com', 'name' => 'Changed', ...$proof])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
        $this->save($ada, ['email' => null, ...$proof])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        $row = $this->row($ada);
        $this->assertSame(['ada@example.com', 'Ada', null], [$row->email, $row->name, $row->pending_email]);
        Notification::assertNothingSent();
    }

    public function test_a_wrong_password_reads_like_the_other_endpoints(): void
    {
        $this->save($this->makeUser('ada@example.com'), ['email' => 'new@example.com', 'password' => 'Wrong-123'])
            ->assertJsonPath('errors.password.0', 'The password is incorrect.');
    }

    public function test_a_save_that_keeps_the_address_asks_for_no_proof(): void
    {
        $ada = $this->makeUser('ada@example.com');

        $this->save($ada, ['name' => 'Ada L'])->assertOk();
        $this->save($ada, ['name' => 'Ada B', 'email' => ' ADA@example.com', 'password' => 'Wrong-123'])->assertOk();

        $this->assertSame('Ada B', $this->row($ada)->name);
        $this->assertTrue(Hash::check(self::PASSWORD, $this->row($ada)->password));
        Notification::assertNothingSent();
    }

    public function test_the_other_rules_on_the_address_stay(): void
    {
        $this->save($this->makeUser('ada@example.com'), ['email' => 'not-an-address', 'password' => self::PASSWORD])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    public function test_clearing_the_address_drops_the_pending_one_too(): void
    {
        $ada = $this->makeUser('ada@example.com');
        $this->save($ada, ['email' => 'new@example.com', 'password' => self::PASSWORD])->assertOk();

        $this->save($ada, ['email' => null, 'password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonPath('data.email', null)
            ->assertJsonPath('data.pending_email', null);

        $this->assertNull($this->row($ada)->pending_email_secret);
        $this->confirm($ada, $this->code('new@example.com'))->assertUnprocessable();
        $this->save($ada->refresh(), ['email' => null, 'name' => 'Free'])->assertOk();
    }

    public function test_an_account_without_a_password_steps_up_with_a_token_that_is_spent_once(): void
    {
        $ada = $this->makeUser('ada@example.com', ['password' => null]);

        $this->save($ada, ['email' => 'new@example.com'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'step_up_required')
            ->assertJsonPath('accepts', ['confirmation_token']);
        $this->assertNull($this->row($ada)->pending_email);

        $token = app(StepUpConfirmations::class)->mint($ada);
        // A request that keeps the address leaves the token alone.
        $this->save($ada, ['name' => 'Ada L', 'confirmation_token' => $token])->assertOk();
        $this->save($ada, ['email' => 'new@example.com', 'confirmation_token' => $token])
            ->assertOk()
            ->assertJsonPath('data.pending_email', 'new@example.com');
        $this->save($ada, ['email' => 'other@example.com', 'confirmation_token' => $token])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'step_up_required');
        $this->assertSame('new@example.com', $this->row($ada)->pending_email);
    }

    public function test_an_account_without_a_password_steps_up_with_its_authenticator(): void
    {
        $ada = $this->makeUser('ada@example.com', [
            'password' => null,
            'two_factor_secret' => encrypt('SECRET'),
            'two_factor_confirmed_at' => now(),
        ]);
        $this->mock(TwoFactorAuthenticationProvider::class)
            ->shouldReceive('verify')
            ->andReturnUsing(fn (string $secret, string $code): bool => $code === '123456');

        $this->save($ada, ['email' => 'new@example.com', 'code' => '000000'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);
        $this->save($ada, ['email' => 'new@example.com', 'code' => '123456'])->assertOk();

        $this->assertSame('new@example.com', $this->row($ada)->pending_email);
    }

    // ------------------------------------------------------------------
    // Guests
    // ------------------------------------------------------------------

    public function test_a_guest_without_a_password_needs_no_proof_and_stays_a_guest(): void
    {
        $guest = $this->makeGuest();

        $this->save($guest, ['email' => 'guest@example.com'])->assertOk()->assertJsonPath('data.email', null);
        $this->confirm($guest, $this->code('guest@example.com'))->assertOk()->assertJsonPath('data.is_guest', true);

        $this->assertSame('guest@example.com', $this->row($guest)->email);
    }

    public function test_a_guest_that_sets_its_password_beside_the_address_is_promoted_by_the_swap(): void
    {
        Event::fake([GuestConverted::class]);
        $guest = $this->makeGuest();

        $this->save($guest, [
            'email' => 'guest@example.com',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertOk()->assertJsonPath('data.is_guest', true);
        $this->assertTrue(Hash::check(self::PASSWORD, (string) $this->row($guest)->password));
        Event::assertNotDispatched(GuestConverted::class);

        $this->confirm($guest, $this->code('guest@example.com'))->assertOk()->assertJsonPath('data.is_guest', false);

        $this->assertNull($this->row($guest)->device_id);
        Event::assertDispatchedTimes(GuestConverted::class, 1);
    }

    public function test_the_first_password_of_a_guest_keeps_its_rules(): void
    {
        $this->save($this->makeGuest(), ['email' => 'guest@example.com', 'password' => self::PASSWORD])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
    }

    public function test_a_guest_that_has_a_password_proves_itself_with_it(): void
    {
        $guest = $this->makeGuest(['password' => Hash::make(self::PASSWORD)]);
        $other = ['password' => 'Other-Password-1', 'password_confirmation' => 'Other-Password-1'];

        $this->save($guest, ['email' => 'guest@example.com', ...$other])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
        $this->save($guest, ['name' => 'Named', ...$other])->assertOk();
        $this->save($guest, ['email' => 'guest@example.com', 'password' => self::PASSWORD])->assertOk();

        $this->assertTrue(Hash::check(self::PASSWORD, (string) $this->row($guest)->password));
        $this->confirm($guest, $this->code('guest@example.com'))->assertOk()->assertJsonPath('data.is_guest', false);
    }

    // ------------------------------------------------------------------
    // The code
    // ------------------------------------------------------------------

    public function test_every_change_replaces_the_code_before_it(): void
    {
        $ada = $this->makeUser('ada@example.com');
        $ask = fn (string $email): TestResponse => $this
            ->save($ada, ['email' => $email, 'password' => self::PASSWORD])
            ->assertOk();

        $ask('b@example.com');
        $first = $this->code('b@example.com');
        $ask('c@example.com');
        $other = $this->code('c@example.com');
        $ask('b@example.com');
        $second = $this->code('b@example.com');

        foreach (array_diff([$first, $other], [$second]) as $dead) {
            $this->confirm($ada, $dead)->assertUnprocessable()->assertExactJson(self::REFUSAL);
        }
        $this->confirm($ada, $second)->assertOk()->assertJsonPath('data.email', 'b@example.com');
    }

    public function test_a_code_expires_after_fifteen_minutes(): void
    {
        $this->freezeSecond();
        $ada = $this->makeUser('ada@example.com');
        $this->save($ada, ['email' => 'new@example.com', 'password' => self::PASSWORD])->assertOk();

        $this->travel(15)->minutes();

        $this->confirm($ada, $this->code('new@example.com'))->assertUnprocessable()->assertExactJson(self::REFUSAL);
        $this->save($ada, ['name' => 'Ada'])
            ->assertJsonPath('data.pending_email', null)
            ->assertJsonPath('data.pending_email_expires_at', null);
    }

    public function test_the_right_code_is_dead_after_the_last_guess(): void
    {
        config(['magic-starter.otp.max_guesses' => 3]);
        $ada = $this->makeUser('ada@example.com');
        $this->save($ada, ['email' => 'new@example.com', 'password' => self::PASSWORD])->assertOk();
        $updatedAt = $this->row($ada)->updated_at;
        $code = $this->code('new@example.com');
        $this->travel(1)->minutes();

        foreach (range(1, 3) as $ignored) {
            $this->confirm($ada, $this->otherThan($code))->assertUnprocessable()->assertExactJson(self::REFUSAL);
        }
        $this->assertSame(3, (int) $this->row($ada)->pending_email_guesses);
        $this->assertSame($updatedAt, $this->row($ada)->updated_at);

        $this->confirm($ada, $code)->assertUnprocessable()->assertExactJson(self::REFUSAL);

        // A new request starts its own count.
        $this->save($ada, ['email' => 'new@example.com', 'password' => self::PASSWORD])->assertOk();
        $this->confirm($ada, $this->code('new@example.com'))->assertOk();
    }

    public function test_the_last_allowed_guess_may_be_the_right_one(): void
    {
        config(['magic-starter.otp.max_guesses' => 2]);
        $ada = $this->makeUser('ada@example.com');
        $this->save($ada, ['email' => 'new@example.com', 'password' => self::PASSWORD])->assertOk();
        $code = $this->code('new@example.com');

        $this->confirm($ada, $this->otherThan($code))->assertUnprocessable();
        $this->confirm($ada, $code)->assertOk();
    }

    public function test_a_code_is_refused_with_nothing_pending_and_validated_first(): void
    {
        $ada = $this->makeUser('ada@example.com');

        $this->confirm($ada, '123456')->assertUnprocessable()->assertExactJson(self::REFUSAL);
        $this->confirm($ada, '12345')->assertUnprocessable()->assertJsonValidationErrors(['code']);
        $this->postJson('/user/pending-email/confirm', ['code' => '123456'])->assertUnauthorized();
    }

    public function test_the_first_of_two_accounts_to_prove_an_address_gets_it(): void
    {
        $ada = $this->makeUser('ada@example.com');
        $eve = $this->makeUser('eve@example.com');
        $this->save($ada, ['email' => 'new@example.com', 'password' => self::PASSWORD])->assertOk();
        $adas = $this->code('new@example.com');
        $this->save($eve, ['email' => 'new@example.com', 'password' => self::PASSWORD])->assertOk();
        $eves = $this->code('new@example.com');

        $this->confirm($eve, $eves)->assertOk();
        $this->confirm($ada, $adas)->assertUnprocessable()->assertExactJson(self::REFUSAL);

        $this->assertSame('ada@example.com', $this->row($ada)->email);
        $this->assertSame('new@example.com', $this->row($eve)->email);
    }

    /**
     * The address is inserted after the check and before the save, so only the unique index sees it.
     */
    public function test_an_address_taken_during_the_swap_is_the_same_refusal(): void
    {
        $ada = $this->makeUser('ada@example.com');
        $this->save($ada, ['email' => 'new@example.com', 'password' => self::PASSWORD])->assertOk();
        PendingEmailTestUser::updating(function (PendingEmailTestUser $user): void {
            if ($user->isDirty('email')) {
                DB::table('users')->insert([
                    'id' => (string) Str::uuid(),
                    'name' => 'Eve',
                    'email' => 'new@example.com',
                ]);
            }
        });

        $this->confirm($ada, $this->code('new@example.com'))->assertUnprocessable()->assertExactJson(self::REFUSAL);

        $this->assertSame('ada@example.com', $this->row($ada)->email);
        $this->assertSame(1, (int) $this->row($ada)->pending_email_guesses);
    }

    public function test_a_swap_a_model_event_stops_is_a_refusal(): void
    {
        Event::fake([Verified::class]);
        $ada = $this->makeUser('ada@example.com');
        $this->save($ada, ['email' => 'new@example.com', 'password' => self::PASSWORD])->assertOk();
        PendingEmailTestUser::updating(
            fn (PendingEmailTestUser $user): ?bool => $user->isDirty('email') ? false : null,
        );

        $this->confirm($ada, $this->code('new@example.com'))->assertUnprocessable()->assertExactJson(self::REFUSAL);

        $this->assertSame('ada@example.com', $this->row($ada)->email);
        Event::assertNotDispatched(Verified::class);
    }

    public function test_the_swap_announces_the_address_and_moves_the_newsletter_copy(): void
    {
        $level = null;
        Event::listen(Verified::class, function () use (&$level): void {
            $level = DB::transactionLevel();
        });
        $ada = $this->makeUser('ada@example.com');
        NewsletterSubscriber::query()->create(['user_id' => $ada->getKey(), 'email' => 'ada@example.com']);
        $this->save($ada, ['email' => 'new@example.com', 'password' => self::PASSWORD])->assertOk();
        $this->assertSame('ada@example.com', NewsletterSubscriber::query()->sole()->email);

        $this->confirm($ada, $this->code('new@example.com'))->assertOk();

        $this->assertSame('new@example.com', NewsletterSubscriber::query()->sole()->email);
        $this->assertSame(0, $level);
    }

    /**
     * Proving the mailbox severs what its owner never confirmed, as the verification link does.
     */
    public function test_the_swap_severs_the_links_nobody_confirmed(): void
    {
        $ada = $this->makeUser('ada@example.com');
        $ada->socialAccounts()->forceCreate([
            'provider' => 'google',
            'provider_user_id' => '1',
            'owner_confirmed' => false,
        ]);
        $this->save($ada, ['email' => 'new@example.com', 'password' => self::PASSWORD])->assertOk();

        $this->confirm($ada, $this->code('new@example.com'))->assertOk();

        $this->assertSame(0, $ada->socialAccounts()->count());
        $this->assertSame(0, $ada->tokens()->count());
    }

    public function test_integer_keys_work_by_code(): void
    {
        $this->useIntegerKeys();
        $ada = $this->makeUser('ada@example.com');
        $this->assertIsInt($ada->getKey());

        $this->save($ada, ['email' => 'new@example.com', 'password' => self::PASSWORD])->assertOk();
        $this->confirm($ada, $this->code('new@example.com'))
            ->assertOk()
            ->assertJsonPath('data.email', 'new@example.com');
    }

    // ------------------------------------------------------------------
    // The link
    // ------------------------------------------------------------------

    #[DefineEnvironment('linkMode')]
    public function test_a_link_swaps_the_address_and_answers_the_same_when_opened_twice(): void
    {
        $this->freezeSecond();
        config(['magic-starter.frontend_url' => 'https://app.example.com']);
        $ada = $this->makeUser('ada@example.com');
        $this->save($ada, ['email' => 'new@example.com', 'password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonPath('data.pending_email_expires_at', now()->addMinutes(60)->toJSON());
        $link = $this->link('new@example.com');
        $this->assertStringStartsWith('https://app.example.com/auth/verify-email?', $link);
        $verified = ['message' => 'Email verified successfully.'];

        $this->open($link)->assertOk()->assertExactJson($verified);
        $row = $this->row($ada);
        $this->assertSame(['new@example.com', null], [$row->email, $row->pending_email]);
        $this->assertNotNull($row->email_verified_at);

        $this->open($link)->assertOk()->assertExactJson($verified);
        $this->assertEquals($row, $this->row($ada));

        // The link says nothing once the address it proved is no longer the account's.
        DB::table('users')->where('id', $ada->getKey())->update(['email' => 'later@example.com']);
        $this->open($link)->assertForbidden();
    }

    #[DefineEnvironment('linkMode')]
    public function test_without_a_client_the_link_is_the_api_route(): void
    {
        config(['magic-starter.frontend_url' => null, 'app.frontend_url' => null]);
        $ada = $this->makeUser('ada@example.com');
        $this->save($ada, ['email' => 'new@example.com', 'password' => self::PASSWORD])->assertOk();

        $this->getJson($this->link('new@example.com'))->assertOk();

        $this->assertSame('new@example.com', $this->row($ada)->email);
    }

    #[DefineEnvironment('linkMode')]
    public function test_every_change_replaces_the_link_before_it(): void
    {
        $ada = $this->makeUser('ada@example.com');
        $links = [];

        foreach (['b@example.com', 'c@example.com', 'b@example.com'] as $email) {
            $this->save($ada, ['email' => $email, 'password' => self::PASSWORD])->assertOk();
            $links[] = $this->link($email);
        }

        $this->open($links[0])->assertForbidden()->assertExactJson(['message' => 'Invalid verification link.']);
        $this->open($links[1])->assertForbidden();
        $this->assertSame('ada@example.com', $this->row($ada)->email);
        $this->open($links[2])->assertOk();
        $this->assertSame('b@example.com', $this->row($ada)->email);
    }

    #[DefineEnvironment('linkMode')]
    public function test_a_link_ends_with_its_hour_its_account_and_a_taken_address(): void
    {
        $this->freezeSecond();
        $ada = $this->makeUser('ada@example.com');
        $this->save($ada, ['email' => 'new@example.com', 'password' => self::PASSWORD])->assertOk();
        $link = $this->link('new@example.com');

        $eve = $this->makeUser('new@example.com');
        $this->open($link)->assertForbidden();
        $eve->forceDelete();

        $this->travel(61)->minutes();
        $this->open($link)->assertForbidden()->assertJsonPath('message', 'Invalid signature.');
        $this->assertSame('ada@example.com', $this->row($ada)->email);

        $this->save($ada, ['email' => 'new@example.com', 'password' => self::PASSWORD])->assertOk();
        $link = $this->link('new@example.com');
        $ada->tokens()->delete();
        $ada->delete();
        $this->open($link)->assertNotFound();
    }

    /**
     * The link's route has no session, so nothing before the action asks whether the account is suspended.
     */
    #[DefineEnvironment('linkMode')]
    public function test_a_link_moves_no_suspended_account(): void
    {
        config(['magic-starter.features' => [...$this->features, 'suspensions']]);
        (require __DIR__ . '/../../database/migrations/add_suspension_columns_to_users_table.php')->up();
        $ada = $this->makeUser('ada@example.com');
        $this->save($ada, ['email' => 'new@example.com', 'password' => self::PASSWORD])->assertOk();
        $link = $this->link('new@example.com');
        DB::table('users')->where('id', $ada->getKey())->update(['suspended_at' => now()]);

        $this->open($link)->assertForbidden()->assertExactJson(['message' => 'Invalid verification link.']);
        $this->assertSame('ada@example.com', $this->row($ada)->email);

        DB::table('users')->where('id', $ada->getKey())->update(['suspended_at' => null]);
        $this->open($link)->assertOk();
        $this->assertSame('new@example.com', $this->row($ada)->email);
    }

    #[DefineEnvironment('linkMode')]
    public function test_a_guest_reaches_the_swap_through_the_link(): void
    {
        $guest = $this->makeGuest();
        $this->save($guest, [
            'email' => 'guest@example.com',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertOk();

        $this->open($this->link('guest@example.com'))->assertOk();

        $row = $this->row($guest);
        $this->assertSame('guest@example.com', $row->email);
        $this->assertFalse((bool) $row->is_guest);
    }

    #[DefineEnvironment('linkMode')]
    public function test_a_malformed_id_is_not_found_without_a_query(): void
    {
        DB::enableQueryLog();

        $this->getJson(URL::temporarySignedRoute(
            'verification.verify',
            now()->addHour(),
            ['id' => 'nonsense', 'hash' => 'x'],
            absolute: false,
        ))->assertNotFound();

        $this->assertSame([], DB::getQueryLog());
    }

    #[DefineEnvironment('linkMode')]
    public function test_a_dead_link_is_refused_on_a_user_model_that_verifies_no_address(): void
    {
        MagicStarter::useUserModel(ConcreteUser::class);

        $this->getJson(URL::temporarySignedRoute(
            'verification.verify',
            now()->addHour(),
            ['id' => $this->makeUser('ada@example.com')->getKey(), 'hash' => 'dead'],
            absolute: false,
        ))->assertForbidden();
    }

    #[DefineEnvironment('linkMode')]
    public function test_integer_keys_work_by_link(): void
    {
        $this->useIntegerKeys();
        $ada = $this->makeUser('ada@example.com');

        $this->save($ada, ['email' => 'new@example.com', 'password' => self::PASSWORD])->assertOk();
        $this->open($this->link('new@example.com'))->assertOk();

        $this->assertSame('new@example.com', $this->row($ada)->email);
    }

    #[DefineEnvironment('linkMode')]
    public function test_the_confirm_route_needs_the_code_feature(): void
    {
        $this->confirm($this->makeUser('ada@example.com'), '123456')->assertNotFound();
        $this->postJson('/email/verification-notification')->assertNotFound();
    }

    // ------------------------------------------------------------------
    // The mails
    // ------------------------------------------------------------------

    #[TestWith(['en', '15 minutes', 'nothing has changed'])]
    #[TestWith(['tr', '15 dakika', 'hiçbir şey değişmedi'])]
    public function test_the_mails_are_queued_encrypted_and_in_the_language_of_the_request(
        string $locale,
        string $minutes,
        string $unchanged,
    ): void {
        $this->app->setLocale($locale);
        $this->makeUser('taken@example.com');
        $ada = $this->makeUser('ada@example.com');
        $this->save($ada, ['email' => 'new@example.com', 'password' => self::PASSWORD])->assertOk();
        $this->save($ada, ['email' => 'taken@example.com', 'password' => self::PASSWORD])->assertOk();
        $mails = [
            $this->mailTo('new@example.com', PendingEmailNotification::class),
            $this->mailTo('taken@example.com', EmailAddressInUseNotification::class),
        ];

        foreach ($mails as $mail) {
            $this->assertInstanceOf(ShouldQueue::class, $mail);
            $this->assertInstanceOf(ShouldBeEncrypted::class, $mail);
            $this->assertSame($locale, $mail->locale);
        }

        $code = $this->code('new@example.com');
        [$pending, $used] = array_map(fn ($mail) => $mail->toMail(new AnonymousNotifiable), $mails);
        $this->assertStringNotContainsString($code, $pending->subject);
        $this->assertStringContainsString($code, implode(' ', $pending->introLines));
        $this->assertStringContainsString($minutes, implode(' ', $pending->introLines));
        $this->assertStringContainsString($unchanged, mb_strtolower(implode(' ', $used->introLines)));
        $this->assertStringNotContainsString('magic-starter::', implode(' ', [
            $pending->subject,
            ...$pending->introLines,
            $used->subject,
            ...$used->introLines,
        ]));
        Notification::assertSentOnDemandTimes(VerifyEmailNotification::class, 0);
    }

    #[DefineEnvironment('linkMode')]
    #[TestWith(['en', '60 minutes', 'Confirm Email Address'])]
    #[TestWith(['tr', '60 dakika', 'E-posta adresini onaylayın'])]
    public function test_the_link_mail_carries_the_link_and_how_long_it_works(
        string $locale,
        string $minutes,
        string $action,
    ): void {
        $this->app->setLocale($locale);
        $ada = $this->makeUser('ada@example.com');
        $this->save($ada, ['email' => 'new@example.com', 'password' => self::PASSWORD])->assertOk();

        $mail = $this->mailTo('new@example.com', PendingEmailNotification::class)->toMail(new AnonymousNotifiable);

        $this->assertSame([$action, $this->link('new@example.com')], [$mail->actionText, $mail->actionUrl]);
        $this->assertStringContainsString($minutes, implode(' ', $mail->outroLines));
        $this->assertStringNotContainsString('magic-starter::', implode(' ', [
            $mail->subject,
            ...$mail->introLines,
            ...$mail->outroLines,
        ]));
    }

    // ------------------------------------------------------------------
    // Off
    // ------------------------------------------------------------------

    /**
     * The columns do not exist here, so a read or a write of one would fail.
     */
    #[DefineEnvironment('featureOff')]
    public function test_nothing_changes_with_the_feature_off(): void
    {
        $this->assertNotContains(
            'throttle:magic-starter-identity-check',
            Route::getRoutes()->match(Request::create('/user/profile', 'PUT'))->gatherMiddleware(),
        );
        $this->makeUser('taken@example.com');
        $ada = $this->makeUser('ada@example.com');

        $this->save($ada, ['email' => 'taken@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
        $this->save($ada, ['email' => 'new@example.com'])
            ->assertOk()
            ->assertJsonPath('data.email', 'new@example.com')
            ->assertJsonMissingPath('data.pending_email')
            ->assertJsonMissingPath('data.pending_email_expires_at');
        $this->confirm($ada, '123456')->assertNotFound();
        $this->getJson('/email/verify/' . $ada->getKey() . '/hash')->assertNotFound();
    }

    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeUser(string $email, array $attributes = []): PendingEmailTestUser
    {
        return PendingEmailTestUser::query()->forceCreate([
            'name' => 'Ada',
            'email' => $email,
            'email_verified_at' => Carbon::parse('2030-01-01 10:00:00'),
            'password' => Hash::make(self::PASSWORD),
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeGuest(array $attributes = []): PendingEmailTestUser
    {
        return PendingEmailTestUser::query()->forceCreate([
            'name' => 'Guest',
            'is_guest' => true,
            'device_id' => 'device-1',
            ...$attributes,
        ]);
    }

    private function row(PendingEmailTestUser $user): \stdClass
    {
        return DB::table('users')->where('id', $user->getKey())->sole();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function save(PendingEmailTestUser $user, array $input): TestResponse
    {
        return $this->send($user->createToken('test')->plainTextToken, 'PUT', '/user/profile', $input);
    }

    private function confirm(PendingEmailTestUser $user, string $code): TestResponse
    {
        return $this->send(
            $user->createToken('test')->plainTextToken,
            'POST',
            '/user/pending-email/confirm',
            ['code' => $code],
        );
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function send(string $token, string $method, string $uri, array $input): TestResponse
    {
        Auth::forgetGuards();
        $response = $this->json($method, $uri, $input, ['Authorization' => "Bearer {$token}"]);
        Auth::forgetGuards();

        return $response;
    }

    private function login(string $email): TestResponse
    {
        return $this->postJson('/auth/login', ['email' => $email, 'password' => self::PASSWORD]);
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
     * @template TMail of BaseNotification
     *
     * @param  class-string<TMail>  $class
     * @return TMail the last one mailed to the address
     */
    private function mailTo(string $address, string $class): BaseNotification
    {
        return Notification::sent(
            new AnonymousNotifiable,
            $class,
            fn ($mail, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === $address,
        )->last();
    }

    private function code(string $address): string
    {
        return (string) $this->mailTo($address, PendingEmailNotification::class)->code;
    }

    private function link(string $address): string
    {
        return (string) $this->mailTo($address, PendingEmailNotification::class)->link;
    }

    private function otherThan(string $code): string
    {
        return $code === '111111' ? '222222' : '111111';
    }

    /**
     * @return array<string, array<int, string|null>>
     */
    private function headers(TestResponse $response): array
    {
        $headers = $response->headers->all();
        unset($headers['date']);

        return $headers;
    }

    private function useIntegerKeys(): void
    {
        config(['magic-starter.use_uuids' => false]);
        Schema::dropAllTables();
        // The listener that fills a uuid stays until it is flushed.
        PendingEmailTestUser::flushEventListeners();
        PersonalAccessToken::flushEventListeners();
        Model::clearBootedModels();
        $this->migrate();
    }
}

/**
 * The mass-assignment surface and the casts of `stubs/models/User.php`: none for the pending columns.
 */
final class PendingEmailTestUser extends Authenticatable implements MustVerifyEmail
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
