<?php

namespace AnilcanCakir\MagicStarter\Tests\Http;

use AnilcanCakir\MagicStarter\Actions\CacheOtpVerifier;
use AnilcanCakir\MagicStarter\Actions\CreateUser;
use AnilcanCakir\MagicStarter\Console\PrunePendingSignUpsCommand;
use AnilcanCakir\MagicStarter\Contracts\CompletesPendingSignUps;
use AnilcanCakir\MagicStarter\Contracts\CreatesUsers;
use AnilcanCakir\MagicStarter\Events\GuestConverted;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Models\PendingSignUp;
use AnilcanCakir\MagicStarter\Models\PersonalAccessToken;
use AnilcanCakir\MagicStarter\Notifications\PendingSignUpNotification;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use AnilcanCakir\MagicStarter\Support\HashCheck;
use AnilcanCakir\MagicStarter\Support\PendingSignUps;
use AnilcanCakir\MagicStarter\Support\VerificationUrl;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use AnilcanCakir\MagicStarter\Traits\HasProfilePhoto;
use AnilcanCakir\MagicStarter\Traits\MustVerifyEmail as VerifiesEmail;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Illuminate\Http\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\SanctumServiceProvider;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * With `pending-sign-up` on, a registration opens no session until its address is proven, and answers alike for a
 * free address and a used one.
 */
final class PendingSignUpTest extends TestCase
{
    private const PASSWORD = 'Password-123';

    /**
     * @var list<string>
     */
    private array $features = [
        'pending-sign-up',
        'email-otp',
        'extended-profile',
    ];

    /**
     * @var array<string, mixed>|null
     */
    private static ?array $received = null;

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
        $app['config']->set('auth.providers.users.model', PendingSignUpTestUser::class);
        $app['config']->set('magic-starter.models.user', PendingSignUpTestUser::class);
        $app['config']->set('magic-starter.features', $this->features);
        // Without a client, the mailed link is the API's own and can be opened here.
        $app['config']->set('app.frontend_url', null);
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

        MagicStarter::useUserModel(PendingSignUpTestUser::class);
        Notification::fake();
        Model::shouldBeStrict();
        self::$received = null;

        $this->migrate();
    }

    protected function tearDown(): void
    {
        Model::shouldBeStrict(false);
        PendingSignUpTestUser::flushEventListeners();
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
            'add_profile_fields_to_users_table',
            'add_two_factor_columns_to_users_table',
            'add_deletion_columns_to_users_table',
            'make_password_nullable_on_users_table',
            ...Features::hasPendingSignUpFeatures() ? ['create_pending_sign_ups_table'] : [],
        ] as $migration) {
            (require __DIR__ . "/../../database/migrations/{$migration}.php")->up();
        }
    }

    // ------------------------------------------------------------------
    // The registration
    // ------------------------------------------------------------------

    public function test_a_registration_answers_with_a_handle_and_no_session(): void
    {
        $this->freezeSecond();

        $response = $this->register('Ada@Example.com')
            ->assertStatus(202)
            ->assertJsonPath('data.email', 'ada@example.com')
            ->assertJsonPath('data.expires_at', now()->addDay()->toJSON())
            ->assertJsonPath('message', __('magic-starter::auth.pending_sign_up.sent'))
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('data.user');

        $this->assertSame(['handle', 'email', 'expires_at'], array_keys($response->json('data')));
        $this->assertSame(0, PendingSignUpTestUser::query()->count());

        $row = DB::table('pending_sign_ups')->sole();
        $this->assertTrue(Hash::check(self::PASSWORD, $row->password));
        $this->assertStringNotContainsString($response->json('data.handle'), (string) json_encode($row));
        $this->assertStringNotContainsString($this->token('ada@example.com'), (string) json_encode($row));

        $mail = $this->mailTo('ada@example.com');
        $this->assertInstanceOf(ShouldQueue::class, $mail);
        $this->assertInstanceOf(ShouldBeEncrypted::class, $mail);
    }

    public function test_a_used_address_gets_the_same_answer_the_same_work_and_a_notice_instead_of_a_link(): void
    {
        $this->freezeSecond();
        $this->makeUser('used@example.com');

        [$free, $freeQueries] = $this->recorded(fn (): TestResponse => $this->register('free@example.com'));
        [$used, $usedQueries] = $this->recorded(fn (): TestResponse => $this->register('used@example.com'));

        $this->assertSame($free->getStatusCode(), $used->getStatusCode());
        $this->assertSame($this->headers($free), $this->headers($used));
        $this->assertSame($this->shape($free), $this->shape($used));
        $this->assertSame($freeQueries, $usedQueries);

        $this->assertNotNull($this->mailTo('free@example.com')->link);
        $this->assertNull($this->mailTo('used@example.com')->link);
        Notification::assertCount(2);

        foreach (['free@example.com', 'used@example.com'] as $index => $address) {
            $this->claimSession([$free, $used][$index]->json('data.handle'))
                ->assertStatus(409)
                ->assertJsonPath('code', 'pending_sign_up_unverified');
        }
    }

    public function test_a_password_sign_in_before_the_proof_is_the_401_of_a_wrong_password(): void
    {
        $this->register('ada@example.com');
        $hashChecks = new class extends HashCheck
        {
            public int $calls = 0;

            public function passes(string $value, string $hash): bool
            {
                $this->calls++;

                return parent::passes($value, $hash);
            }
        };
        $this->app->instance(HashCheck::class, $hashChecks);

        $pending = $this->login('ada@example.com');
        Cache::flush();
        $unknown = $this->login('nobody@example.com');

        $pending->assertUnauthorized();
        $this->assertSame($pending->getContent(), $unknown->getContent());
        $this->assertSame(2, $hashChecks->calls);
    }

    public function test_a_phone_alone_and_an_invited_address_keep_their_session(): void
    {
        config(['magic-starter.auth.phone' => true]);

        $this->postJson('/auth/register', [
            'name' => 'Ada',
            'phone' => '+905551112233',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertCreated()->assertJsonStructure(['data' => ['user', 'token']]);
    }

    #[DefineEnvironment('featureOff')]
    public function test_nothing_changes_while_the_feature_is_off(): void
    {
        $this->register('ada@example.com')
            ->assertCreated()
            ->assertJsonStructure(['data' => ['user', 'token']]);
        $this->register('ada@example.com')->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->postJson('/auth/pending-sign-up/session', ['handle' => 'x'])->assertNotFound();
        $this->postJson('/auth/pending-sign-up/resend', ['handle' => 'x'])->assertNotFound();
        $this->getJson('/settings')->assertJsonPath('features.pending_sign_up', false);
    }

    public function test_it_works_with_immutable_dates(): void
    {
        Date::use(CarbonImmutable::class);

        try {
            $handle = $this->register('ada@example.com')->assertStatus(202)->json('data.handle');
            $this->postJson('/auth/pending-sign-up/resend', ['handle' => $handle])->assertStatus(202);
            $this->postJson('/auth/forgot-password', ['email' => 'ada@example.com'])->assertOk();
            $this->assertNotNull($this->mailTo('ada@example.com')->reset);
            $this->putJson('/auth/pending-sign-up', ['handle' => $handle, 'email' => 'new@example.com'])
                ->assertStatus(202);
            $this->open($this->mailTo('new@example.com')->link)->assertOk();
            $this->claimSession($handle)->assertOk();
        } finally {
            Date::useDefault();
        }
    }

    public function test_each_mail_says_what_it_is_for(): void
    {
        $this->makeUser('used@example.com');
        $this->register('free@example.com');
        $link = $this->mailTo('free@example.com');
        $this->register('used@example.com');
        $notice = $this->mailTo('used@example.com')->toMail(new AnonymousNotifiable);
        $this->postJson('/auth/forgot-password', ['email' => 'free@example.com']);
        $reset = $this->mailTo('free@example.com');

        $mail = $link->toMail(new AnonymousNotifiable);
        $this->assertSame(__('magic-starter::mail.pending_sign_up.subject'), $mail->subject);
        $this->assertSame($link->link, $mail->actionUrl);
        $this->assertSame(__('magic-starter::mail.sign_up_address_in_use.subject'), $notice->subject);
        $this->assertNull($notice->actionUrl);
        $mail = $reset->toMail(new AnonymousNotifiable);
        $this->assertSame(__('magic-starter::mail.pending_sign_up_reset.subject'), $mail->subject);
        $this->assertSame($reset->reset, $mail->actionUrl);
    }

    /**
     * Another request can take the address between the check and the write; the account it made then wins.
     */
    #[TestWith(['unique'])]
    #[TestWith(['validation'])]
    public function test_an_account_made_while_the_proof_runs_wins(string $refusal): void
    {
        $handle = $this->register('ada@example.com')->json('data.handle');
        $link = $this->mailTo('ada@example.com')->link;
        $this->app->bind(CreatesUsers::class, fn (): CreatesUsers => new class($refusal) extends CreateUser
        {
            public function __construct(private readonly string $refusal) {}

            public function create(array $input): AuthenticatableContract
            {
                if ($this->refusal === 'unique') {
                    PendingSignUpTestUser::query()->forceCreate(['name' => 'Other', 'email' => $input['email']]);
                    PendingSignUpTestUser::query()->forceCreate(['name' => 'Twice', 'email' => $input['email']]);
                }

                throw ValidationException::withMessages(['email' => 'taken']);
            }
        });

        // The other request commits on a connection of its own; here its account appears once the write rolled back.
        if ($refusal === 'validation') {
            Event::listen(TransactionRolledBack::class, fn () => $this->makeUser('ada@example.com'));
        }

        $this->open($link)->assertStatus(422)->assertJsonPath('code', 'pending_sign_up_link_invalid');
        $this->claimSession($handle)->assertStatus(409);
    }

    public function test_a_refusal_of_the_application_itself_is_not_swallowed(): void
    {
        $this->register('ada@example.com');
        $this->app->bind(CreatesUsers::class, fn (): CreatesUsers => new class extends CreateUser
        {
            public function create(array $input): AuthenticatableContract
            {
                throw ValidationException::withMessages(['company' => 'closed']);
            }
        });

        $this->open($this->mailTo('ada@example.com')->link)->assertStatus(422)->assertJsonValidationErrors('company');
        $this->assertNull(DB::table('pending_sign_ups')->sole()->completed_at);
    }

    public function test_the_prune_skips_a_table_that_was_never_created(): void
    {
        Schema::drop('pending_sign_ups');

        $this->artisan(PrunePendingSignUpsCommand::NAME)->assertSuccessful();
    }

    public function test_with_a_client_the_link_opens_its_verify_page(): void
    {
        config(['magic-starter.frontend_url' => 'https://app.example.test']);

        $this->register('ada@example.com');

        $this->assertStringStartsWith(
            'https://app.example.test/auth/verify-sign-up?id=',
            (string) $this->mailTo('ada@example.com')->link,
        );
    }

    // ------------------------------------------------------------------
    // The proof
    // ------------------------------------------------------------------

    public function test_the_link_creates_the_verified_account_and_opens_a_session(): void
    {
        Event::fake([Registered::class, Verified::class]);
        MagicStarter::useRegisterRules(fn (Request $request): array => [
            'company' => ['required', 'string'],
        ]);
        $this->bindRecordingCreator();

        $this->register('ada@example.com', ['company' => 'Acme', 'locale' => 'tr', 'timezone' => 'Europe/Istanbul']);
        $link = $this->mailTo('ada@example.com')->link;

        $this->open($link)
            ->assertOk()
            ->assertJsonPath('data.user.email', 'ada@example.com')
            ->assertJsonStructure(['data' => ['user', 'token']]);

        $user = PendingSignUpTestUser::query()->sole();
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
        $this->assertSame(['Ada', 'tr', 'Europe/Istanbul'], [$user->name, $user->locale, $user->timezone]);
        $this->assertSame('Acme', self::$received['company']);
        $this->assertNotSame(self::PASSWORD, self::$received['password']);
        Event::assertDispatchedTimes(Registered::class, 1);
        Event::assertDispatchedTimes(Verified::class, 1);
        $this->login('ada@example.com')->assertOk();

        // A second opening says the address is proven and opens nothing.
        $this->open($link)->assertOk()->assertJsonPath('data', null);
        $this->assertSame(1, PendingSignUpTestUser::query()->count());
    }

    public function test_after_the_link_the_handle_opens_one_session(): void
    {
        $handle = $this->register('ada@example.com')->json('data.handle');
        $this->open($this->mailTo('ada@example.com')->link)->assertOk();

        $this->claimSession($handle)
            ->assertOk()
            ->assertJsonPath('data.user.email', 'ada@example.com')
            ->assertJsonStructure(['data' => ['user', 'token']]);

        $this->assertInvalidHandle($this->claimSession($handle));
        $this->assertInvalidHandle($this->postJson('/auth/pending-sign-up/resend', ['handle' => $handle]));
    }

    public function test_the_handle_opens_nothing_once_the_password_was_reset(): void
    {
        $handle = $this->register('ada@example.com')->json('data.handle');
        $this->open($this->mailTo('ada@example.com')->link)->assertOk();
        PendingSignUpTestUser::query()->sole()->forceFill(['remember_token' => 'rotated'])->save();

        $this->assertInvalidHandle($this->claimSession($handle));
    }

    public function test_the_handle_opens_nothing_once_the_password_was_changed(): void
    {
        $handle = $this->register('ada@example.com')->json('data.handle');
        $this->open($this->mailTo('ada@example.com')->link)->assertOk();
        PendingSignUpTestUser::query()->sole()->forceFill(['password' => Hash::make('Another-123')])->save();

        $this->assertInvalidHandle($this->claimSession($handle));
    }

    public function test_a_proven_sign_up_is_not_mailed_again(): void
    {
        $handle = $this->register('ada@example.com')->json('data.handle');
        $this->open($this->mailTo('ada@example.com')->link)->assertOk();

        $this->assertInvalidHandle($this->postJson('/auth/pending-sign-up/resend', ['handle' => $handle]));

        Notification::assertCount(1);
        $this->claimSession($handle)->assertOk();
    }

    /**
     * @param  array<string, string|null>  $change
     */
    #[TestWith(['pending_sign_ups', ['handle_hash' => null]], 'another request spent the handle')]
    #[TestWith(['users', ['remember_token' => 'rotated']], 'the account was reset')]
    public function test_a_handle_overtaken_while_it_is_swapped_opens_nothing(string $table, array $change): void
    {
        $handle = $this->register('ada@example.com')->json('data.handle');
        $this->open($this->mailTo('ada@example.com')->link)->assertOk();
        $tokens = DB::table('personal_access_tokens')->count();
        PendingSignUpTestUser::retrieved(fn () => DB::table($table)->update($change));

        $this->assertInvalidHandle($this->claimSession($handle));

        $this->assertSame($tokens, DB::table('personal_access_tokens')->count());
    }

    public function test_a_link_whose_account_is_reset_while_it_opens_signs_nobody_in(): void
    {
        $this->register('ada@example.com');
        Event::listen(Verified::class, fn () => DB::table('users')->update(['remember_token' => 'rotated']));

        $this->open($this->mailTo('ada@example.com')->link)
            ->assertStatus(422)
            ->assertJsonPath('code', 'pending_sign_up_link_invalid');

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    #[TestWith(['used@example.com'])]
    #[TestWith(['free@example.com'])]
    public function test_a_code_ends_the_handle_whether_or_not_the_address_had_an_account(string $address): void
    {
        $this->makeUser('used@example.com');
        $handle = $this->register($address)->json('data.handle');
        Cache::put(CacheOtpVerifier::key($address), '123456', 600);

        $this->postJson('/auth/otp/verify', ['email' => $address, 'code' => '123456'])->assertOk();

        $this->assertInvalidHandle($this->claimSession($handle));
    }

    public function test_a_reset_of_an_account_ends_the_handles_waiting_for_its_address(): void
    {
        $user = $this->makeUser('used@example.com');
        $handle = $this->register('used@example.com')->json('data.handle');

        $this->postJson('/auth/reset-password', [
            'email' => 'used@example.com',
            'token' => Password::createToken($user),
            'password' => 'Brand-New-123',
            'password_confirmation' => 'Brand-New-123',
        ])->assertOk();

        $this->assertInvalidHandle($this->claimSession($handle));
    }

    public function test_an_unknown_and_an_expired_handle_are_refused_alike(): void
    {
        $handle = $this->register('ada@example.com')->json('data.handle');
        $link = $this->mailTo('ada@example.com')->link;
        $unknown = $this->claimSession(Str::random(64));

        $this->travel(25)->hours();
        $expired = $this->claimSession($handle);

        $this->assertInvalidHandle($unknown);
        $this->assertSame($unknown->getContent(), $expired->getContent());
        $this->open($link)->assertForbidden();
    }

    #[TestWith(['00000000-0000-0000-0000-000000000000'])]
    #[TestWith(['not-a-key'])]
    public function test_a_link_that_names_no_sign_up_is_refused(string $id): void
    {
        $this->register('ada@example.com');
        $link = (string) $this->mailTo('ada@example.com')->link;
        $row = DB::table('pending_sign_ups')->sole();

        $this->open(VerificationUrl::signUp($id, 'token', now()->addHour()))
            ->assertStatus(422)
            ->assertJsonPath('code', 'pending_sign_up_link_invalid');
        $this->open(VerificationUrl::signUp($row->id, 'token', now()->addHour()))
            ->assertStatus(422);
        $this->open($link)->assertOk();
    }

    public function test_resend_mails_a_new_link_and_ends_the_old_one(): void
    {
        $handle = $this->register('ada@example.com')->json('data.handle');
        $old = $this->mailTo('ada@example.com')->link;

        $this->postJson('/auth/pending-sign-up/resend', ['handle' => $handle])
            ->assertStatus(202)
            ->assertJsonPath('data.handle', $handle)
            ->assertJsonPath('data.email', 'ada@example.com');

        $this->open($old)->assertStatus(422);
        $this->open($this->mailTo('ada@example.com')->link)->assertOk();
    }

    public function test_the_address_can_be_changed_before_it_is_proven(): void
    {
        $this->makeUser('used@example.com');
        $handle = $this->register('typo@example.com')->json('data.handle');
        $old = $this->mailTo('typo@example.com')->link;

        $this->putJson('/auth/pending-sign-up', ['handle' => $handle, 'email' => 'Used@example.com'])
            ->assertStatus(202)
            ->assertJsonPath('data.email', 'used@example.com');
        $this->assertNull($this->mailTo('used@example.com')->link);
        $this->open($old)->assertStatus(422);

        $this->putJson('/auth/pending-sign-up', ['handle' => $handle, 'email' => 'ada@example.com'])
            ->assertStatus(202);
        $this->open($this->mailTo('ada@example.com')->link)->assertOk();
        $this->claimSession($handle)->assertOk()->assertJsonPath('data.user.email', 'ada@example.com');
    }

    /**
     * A link opened beside another waiting sign-up creates the account without a password.
     */
    #[TestWith(['Password-Of-1', 'first'])]
    #[TestWith(['Password-Of-2', 'second'])]
    public function test_a_link_opened_beside_another_waiting_sign_up_leaves_no_way_in_but_the_mailbox(
        string $password,
        string $opened,
    ): void {
        $handles = [];
        $links = [];

        foreach (['first' => 'Password-Of-1', 'second' => 'Password-Of-2'] as $name => $chosen) {
            $handles[] = $this->register('ada@example.com', [
                'name' => $name,
                'password' => $chosen,
                'password_confirmation' => $chosen,
            ])->json('data.handle');
            $links[$name] = $this->mailTo('ada@example.com')->link;
        }

        $this->open($links[$opened])->assertOk()->assertJsonPath('data.user.email', 'ada@example.com');

        $user = PendingSignUpTestUser::query()->sole();
        $this->assertSame($opened, $user->name);
        $this->assertNotNull($user->email_verified_at);
        $this->assertNull($user->password);
        Auth::forgetGuards();
        $this->postJson('/auth/login', ['email' => 'ada@example.com', 'password' => $password])->assertStatus(401);

        foreach ($handles as $handle) {
            $this->assertInvalidHandle($this->claimSession($handle));
        }

        // The opened link still says that it worked; the other one is over.
        $this->open($links[$opened])->assertOk()->assertJsonPath('data', null);
        $this->open($links[$opened === 'first' ? 'second' : 'first'])->assertStatus(422);
    }

    public function test_an_expired_sign_up_of_the_address_does_not_count_beside_a_link(): void
    {
        $this->register('ada@example.com');
        PendingSignUp::query()->update(['expires_at' => now()->subMinute()]);
        $handle = $this->register('ada@example.com')->json('data.handle');

        $this->open($this->mailTo('ada@example.com')->link)->assertOk();

        $this->assertNotNull(PendingSignUpTestUser::query()->sole()->password);
        $this->claimSession($handle)->assertOk();
    }

    public function test_an_account_made_another_way_meanwhile_wins(): void
    {
        $handle = $this->register('ada@example.com')->json('data.handle');
        $link = $this->mailTo('ada@example.com')->link;
        $this->makeUser('ada@example.com');

        $this->open($link)->assertStatus(422);

        $this->claimSession($handle)->assertStatus(409);
        $this->assertSame(1, PendingSignUpTestUser::query()->count());
    }

    public function test_the_link_keeps_the_phone_only_where_a_phone_code_signs_nobody_in(): void
    {
        config(['magic-starter.auth.phone' => true]);
        $features = config('magic-starter.features');

        $this->register('ada@example.com', ['phone' => '+905551112233']);
        $this->open($this->mailTo('ada@example.com')->link)->assertOk();

        config(['magic-starter.features' => [...$features, Features::phoneOtp()]]);
        $this->register('grace@example.com', ['phone' => '+905554445566']);
        $this->open($this->mailTo('grace@example.com')->link)->assertOk();

        $this->assertSame(
            '+905551112233',
            PendingSignUpTestUser::query()->where('email', 'ada@example.com')->sole()->phone,
        );
        $this->assertNull(PendingSignUpTestUser::query()->where('email', 'grace@example.com')->sole()->phone);
    }

    public function test_a_phone_somebody_took_meanwhile_is_left_off_the_account(): void
    {
        config(['magic-starter.auth.phone' => true]);
        $this->register('ada@example.com', ['phone' => '+905551112233']);
        $this->makeUser('other@example.com', ['phone' => '+905551112233']);

        $this->open($this->mailTo('ada@example.com')->link)->assertOk();

        $this->assertNull(PendingSignUpTestUser::query()->where('email', 'ada@example.com')->sole()->phone);
    }

    // ------------------------------------------------------------------
    // A reset and a code
    // ------------------------------------------------------------------

    public function test_forgot_password_does_its_work_after_the_response_for_every_address(): void
    {
        $this->makeUser('used@example.com');
        $this->register('pending@example.com');
        Notification::fake();
        // Without the middleware that runs them, the deferred work stays where the test can count it.
        $this->withoutMiddleware(InvokeDeferredCallbacks::class);
        $answers = [];

        foreach (['used@example.com', 'pending@example.com', 'nobody@example.com'] as $address) {
            Cache::flush();
            $answers[] = $this->postJson('/auth/forgot-password', ['email' => $address])->assertOk()->getContent();
        }

        $this->assertCount(1, array_unique($answers));
        $this->assertCount(3, app(DeferredCallbackCollection::class));
        Notification::assertNothingSent();
    }

    public function test_forgot_password_mails_where_the_application_runs_no_deferred_work_itself(): void
    {
        $this->register('ada@example.com');
        $kernel = $this->app->make(Kernel::class);
        $kernel->setGlobalMiddleware(array_values(array_diff(
            $kernel->getGlobalMiddleware(),
            [InvokeDeferredCallbacks::class],
        )));

        $this->postJson('/auth/forgot-password', ['email' => 'ada@example.com'])->assertOk();

        $this->assertNotNull($this->mailTo('ada@example.com')->reset);
    }

    public function test_the_reset_mails_of_a_pending_sign_up_are_limited_for_its_address(): void
    {
        config(['magic-starter.pending_sign_up.mails_per_address_per_day' => 2]);
        $this->register('ada@example.com');
        $ask = fn () => $this->postJson('/auth/forgot-password', ['email' => 'ada@example.com'])->assertOk();

        $ask();
        $ask();
        Notification::assertCount(2);

        $this->travel(2)->minutes();
        $ask();
        Notification::assertCount(3);

        $this->travel(2)->minutes();
        $ask();
        Notification::assertCount(3);
    }

    public function test_a_reset_mail_near_the_end_of_a_sign_up_says_how_long_it_still_works(): void
    {
        $this->freezeSecond();
        $this->register('ada@example.com');
        $this->travel(1430)->minutes();

        $this->postJson('/auth/forgot-password', ['email' => 'ada@example.com'])->assertOk();

        $this->assertSame(10, $this->mailTo('ada@example.com')->minutes);
    }

    public function test_a_reset_link_completes_a_pending_sign_up_with_the_new_password(): void
    {
        config(['magic-starter.auth.phone' => true]);
        $handle = $this->register('ada@example.com', ['phone' => '+905551112233'])->json('data.handle');
        $link = $this->mailTo('ada@example.com')->link;
        $this->postJson('/auth/forgot-password', ['email' => 'ada@example.com'])->assertOk();

        parse_str((string) parse_url((string) $this->mailTo('ada@example.com')->reset, PHP_URL_QUERY), $query);
        $this->assertSame('ada@example.com', $query['email']);

        $this->postJson('/auth/reset-password/check', $query)->assertNoContent();
        $this->postJson('/auth/reset-password', [
            ...$query,
            'password' => 'Brand-New-123',
            'password_confirmation' => 'Brand-New-123',
        ])->assertOk()->assertExactJson(['data' => null, 'message' => __('passwords.reset')]);

        $user = PendingSignUpTestUser::query()->sole();
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue(Hash::check('Brand-New-123', $user->password));
        $this->assertNull($user->phone);

        // Whoever started the sign-up may not be who owns the mailbox: nothing of theirs opens the account.
        $this->assertInvalidHandle($this->claimSession($handle));
        $this->open($link)->assertStatus(422);
        // The reset routes share a limit of three a minute for one address.
        Cache::flush();
        $this->postJson('/auth/reset-password/check', $query)->assertStatus(422);
    }

    #[TestWith([true, false, null])]
    #[TestWith([true, true, '+905551112233'])]
    #[TestWith([false, false, '+905551112233'])]
    public function test_a_reset_removes_the_phone_of_an_unproven_account_where_a_phone_code_signs_in(
        bool $phoneCodes,
        bool $isProven,
        ?string $expected,
    ): void {
        config(['magic-starter.features' => [
            ...config('magic-starter.features'),
            ...$phoneCodes ? [Features::phoneOtp()] : [],
        ]]);
        $user = $this->makeUser('ada@example.com', [
            'phone' => '+905551112233',
            'email_verified_at' => $isProven ? now() : null,
        ]);

        $this->postJson('/auth/reset-password', [
            'token' => Password::broker()->createToken($user),
            'email' => 'ada@example.com',
            'password' => 'Brand-New-123',
            'password_confirmation' => 'Brand-New-123',
        ])->assertOk();

        $this->assertTrue(Hash::check('Brand-New-123', $user->refresh()->password));
        $this->assertSame($expected, $user->phone);
    }

    public function test_a_reset_turns_a_guest_into_an_account_of_the_mailbox_owner(): void
    {
        Event::fake([GuestConverted::class]);
        config(['magic-starter.features' => [
            ...config('magic-starter.features'),
            Features::phoneOtp(),
            Features::guestAuth(),
        ]]);
        $user = $this->makeUser('ada@example.com', [
            'phone' => '+905551112233',
            'email_verified_at' => null,
            'password' => null,
            'is_guest' => true,
            'device_id' => 'device-1',
        ]);

        $this->postJson('/auth/reset-password', [
            'token' => Password::broker()->createToken($user),
            'email' => 'ada@example.com',
            'password' => 'Brand-New-123',
            'password_confirmation' => 'Brand-New-123',
        ])->assertOk();

        $user->refresh();
        $this->assertTrue(Hash::check('Brand-New-123', $user->password));
        $this->assertFalse((bool) $user->is_guest);
        $this->assertNull($user->device_id);
        $this->assertNull($user->phone);
        Event::assertDispatchedTimes(GuestConverted::class, 1);
    }

    public function test_an_unknown_address_and_a_bad_token_get_one_422(): void
    {
        $this->register('ada@example.com');
        $this->makeUser('used@example.com');
        $input = ['token' => 'nope', 'password' => 'Brand-New-123', 'password_confirmation' => 'Brand-New-123'];
        $answers = [];

        foreach (['ada@example.com', 'used@example.com', 'nobody@example.com'] as $address) {
            Cache::flush();
            $answers[] = $this->postJson('/auth/reset-password', [...$input, 'email' => $address])
                ->assertStatus(422)
                ->getContent();
        }

        $this->assertCount(1, array_unique($answers));
    }

    public function test_a_code_completes_a_pending_sign_up_without_its_password(): void
    {
        config(['magic-starter.auth.phone' => true]);
        $handle = $this->register('ada@example.com', ['name' => 'Ada L', 'phone' => '+905551112233'])
            ->json('data.handle');
        $link = $this->mailTo('ada@example.com')->link;
        Cache::put(CacheOtpVerifier::key('ada@example.com'), '123456', 600);

        $this->postJson('/auth/otp/verify', ['email' => 'ada@example.com', 'code' => '123456'])
            ->assertOk()
            ->assertJsonPath('data.user.name', 'Ada L');

        $user = PendingSignUpTestUser::query()->sole();
        $this->assertNull($user->password);
        $this->assertNull($user->phone);
        $this->assertNotNull($user->email_verified_at);
        $this->assertInvalidHandle($this->claimSession($handle));
        $this->open($link)->assertStatus(422);
    }

    // ------------------------------------------------------------------
    // Keys and locks
    // ------------------------------------------------------------------

    public function test_it_works_with_integer_keys(): void
    {
        config(['magic-starter.use_uuids' => false]);
        Schema::dropAllTables();
        // The listener that fills a uuid stays until it is flushed.
        PendingSignUpTestUser::flushEventListeners();
        PersonalAccessToken::flushEventListeners();
        PendingSignUp::flushEventListeners();
        Model::clearBootedModels();
        $this->migrate();

        $handle = $this->register('ada@example.com')->assertStatus(202)->json('data.handle');
        $this->open($this->mailTo('ada@example.com')->link)->assertOk();

        $this->claimSession($handle)->assertOk();
        $this->assertSame(1, (int) PendingSignUpTestUser::query()->sole()->getKey());
    }

    /**
     * A proof that arrives while another transaction holds the sign-up waits for it: it gives up on a lock timeout
     * here, which proves that it made no account on what it could read without the lock.
     */
    public function test_a_proof_waits_for_whoever_holds_the_sign_up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Row locks show only on PostgreSQL; run with DB_CONNECTION=pgsql.');
        }

        $this->register('ada@example.com');
        $link = (string) $this->mailTo('ada@example.com')->link;

        config()->set('database.connections.pending_sign_up_holder', config('database.connections.pgsql'));
        $holder = DB::connection('pending_sign_up_holder');
        $holder->beginTransaction();
        $holder->select('select id from pending_sign_ups for update');
        DB::statement("set lock_timeout = '300ms'");

        $this->withoutExceptionHandling();

        try {
            $this->open($link);
            $this->fail('The proof read a row another transaction holds.');
        } catch (QueryException $exception) {
            // 55P03: lock_not_available, the lock timeout and nothing else.
            $this->assertSame('55P03', $exception->getCode());
        }

        $holder->rollBack();
        $holder->disconnect();

        $this->assertSame(0, PendingSignUpTestUser::query()->count());
        $this->open($link)->assertOk();
    }

    /**
     * MySQL's default collation finds `víctim@` under `victim@`; a case-blind column stands in for it here.
     */
    public function test_an_address_the_database_only_takes_for_the_same_touches_nothing(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('The case-blind column is SQLite syntax.');
        }

        Schema::table('pending_sign_ups', function ($table): void {
            $table->string('email')->collation('nocase')->change();
        });
        $handle = $this->register('ada@example.com')->json('data.handle');
        $signUps = app(PendingSignUps::class);

        $signUps->sendResetLink(['email' => 'ADA@example.com']);
        app(CompletesPendingSignUps::class)->byCode('ADA@example.com');
        $signUps->end('ADA@example.com');

        Notification::assertCount(1);
        $this->assertSame(0, PendingSignUpTestUser::query()->count());
        $this->claimSession($handle)->assertStatus(409);
    }

    // ------------------------------------------------------------------
    // Limits and pruning
    // ------------------------------------------------------------------

    public function test_one_receiving_address_is_mailed_a_limited_number_of_times_a_day(): void
    {
        config(['magic-starter.pending_sign_up.mails_per_address_per_day' => 3]);
        $this->makeUser('used@example.com');

        foreach (['free@example.com', 'used@example.com'] as $index => $address) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$index}"]);
            $handle = $this->register($address)->assertStatus(202)->json('data.handle');
            $this->postJson('/auth/pending-sign-up/resend', ['handle' => $handle])->assertStatus(202);
            $this->putJson('/auth/pending-sign-up', ['handle' => $handle, 'email' => $address])->assertStatus(202);

            $this->postJson('/auth/pending-sign-up/resend', ['handle' => $handle])->assertStatus(429);
        }
    }

    public function test_a_resend_counts_against_the_address_of_its_sign_up_alone(): void
    {
        config(['magic-starter.pending_sign_up.mails_per_address_per_day' => 2]);
        $handle = $this->register('ada@example.com')->json('data.handle');
        $resend = fn (string $email): TestResponse => $this->postJson('/auth/pending-sign-up/resend', [
            'handle' => $handle,
            'email' => $email,
        ]);

        $resend('one@example.com')->assertStatus(202);
        $resend('two@example.com')->assertStatus(429);
    }

    public function test_one_network_address_asks_for_a_limited_number_of_mails_an_hour(): void
    {
        config(['magic-starter.pending_sign_up.requests_per_hour_per_ip' => 2]);

        $this->register('one@example.com')->assertStatus(202);
        $this->register('two@example.com')->assertStatus(202);
        $this->register('three@example.com')->assertStatus(429);
    }

    public function test_the_prune_removes_only_expired_sign_ups(): void
    {
        $this->register('old@example.com');
        $this->travel(25)->hours();
        Cache::flush();
        $this->register('new@example.com');

        $this->artisan(PrunePendingSignUpsCommand::NAME)->assertSuccessful();

        $this->assertSame(['new@example.com'], PendingSignUp::query()->pluck('email')->all());
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function bindRecordingCreator(): void
    {
        $this->app->bind(CreatesUsers::class, fn (): CreatesUsers => new class extends CreateUser
        {
            public function create(array $input): AuthenticatableContract
            {
                PendingSignUpTest::receive($input);

                return parent::create($input);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function receive(array $input): void
    {
        self::$received = $input;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function register(string $email, array $overrides = []): TestResponse
    {
        return $this->postJson('/auth/register', [
            'name' => 'Ada',
            'email' => $email,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            ...$overrides,
        ]);
    }

    private function login(string $email): TestResponse
    {
        return $this->postJson('/auth/login', ['email' => $email, 'password' => self::PASSWORD]);
    }

    private function claimSession(string $handle): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/auth/pending-sign-up/session', ['handle' => $handle]);
    }

    /**
     * Open the link as the API serves it without a client.
     */
    private function open(string $link): TestResponse
    {
        Auth::forgetGuards();

        return $this->getJson($link);
    }

    private function assertInvalidHandle(TestResponse $response): void
    {
        $response->assertStatus(422)
            ->assertJsonPath('code', 'pending_sign_up_invalid')
            ->assertJsonValidationErrors('handle');
    }

    /**
     * @param  callable(): TestResponse  $request
     * @return array{TestResponse, list<string>}
     */
    private function recorded(callable $request): array
    {
        Cache::flush();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $request();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return [$response, $queries];
    }

    /**
     * The answer with what differs between any two sign-ups taken out.
     *
     * @return array<string, mixed>
     */
    private function shape(TestResponse $response): array
    {
        $body = $response->json();
        $this->assertSame(64, strlen($body['data']['handle']));
        unset($body['data']['handle'], $body['data']['email']);

        return $body;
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

    /**
     * The last sign-up mail to the address.
     */
    private function mailTo(string $address): PendingSignUpNotification
    {
        return Notification::sent(
            new AnonymousNotifiable,
            PendingSignUpNotification::class,
            fn ($mail, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === $address,
        )->last();
    }

    private function token(string $address): string
    {
        preg_match('#/verify/[^/]+/([^/?]+)#', (string) $this->mailTo($address)->link, $matches);

        return $matches[1];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeUser(string $email, array $attributes = []): PendingSignUpTestUser
    {
        return PendingSignUpTestUser::query()->forceCreate([
            'name' => 'Holder',
            'email' => $email,
            'email_verified_at' => now(),
            'password' => Hash::make(self::PASSWORD),
            ...$attributes,
        ]);
    }
}

final class PendingSignUpTestUser extends Authenticatable implements MustVerifyEmail
{
    use ConditionallyUsesUuids;
    use HasApiTokens;
    use HasProfilePhoto;
    use Notifiable;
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
        'locale',
        'timezone',
    ];
}
