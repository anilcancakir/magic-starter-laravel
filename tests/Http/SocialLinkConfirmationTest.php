<?php

namespace AnilcanCakir\MagicStarter\Tests\Http;

use AnilcanCakir\MagicStarter\Console\PruneSocialLinkConfirmationsCommand;
use AnilcanCakir\MagicStarter\Contracts\UpdatesUserPasswords;
use AnilcanCakir\MagicStarter\Contracts\UpdatesUserProfiles;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Models\SocialAccount;
use AnilcanCakir\MagicStarter\Notifications\SocialLinkConfirmationNotification;
use AnilcanCakir\MagicStarter\Social\AppleProviderFactory;
use AnilcanCakir\MagicStarter\Social\SocialFlowStore;
use AnilcanCakir\MagicStarter\Social\SocialSignInRefused;
use AnilcanCakir\MagicStarter\Social\VerifiedIdentity;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use AnilcanCakir\MagicStarter\Support\SocialLinkConfirmations;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use AnilcanCakir\MagicStarter\Traits\HasSocialAccounts;
use AnilcanCakir\MagicStarter\Traits\TwoFactorAuthenticatable;
use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\SanctumServiceProvider;
use Laravel\Socialite\SocialiteServiceProvider;
use OpenSSLAsymmetricKey;
use Orchestra\Testbench\Attributes\DefineEnvironment;

/**
 * With `social-link-confirmation` on, a verified provider identity meeting an account that cannot be claimed mails
 * that address a link; opening it joins the provider and lets the device that started finish its sign-in.
 */
final class SocialLinkConfirmationTest extends TestCase
{
    private const GOOGLE_CERTS = 'https://www.googleapis.com/oauth2/v3/certs';

    private const GOOGLE_CLIENT = 'ios-client.apps.googleusercontent.com';

    private const APPLE_BUNDLE_ID = 'com.example.app';

    private const EMAIL = 'jane@example.com';

    private const PASSWORD = 'Password-123';

    /**
     * @var list<string>
     */
    private array $features = [
        'social-login',
        'social-link-confirmation',
        'two-factor-authentication',
        'suspensions',
    ];

    private OpenSSLAsymmetricKey $signingKey;

    private int $tokens = 0;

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
        $app['config']->set('auth.providers.users.model', SocialLinkTestUser::class);
        $app['config']->set('magic-starter.models.user', SocialLinkTestUser::class);
        $app['config']->set('magic-starter.features', $this->features);
        $app['config']->set('magic-starter.social.providers', ['google']);
        // Without a client, the mailed link is the API's own and can be opened here.
        $app['config']->set('app.frontend_url', null);
    }

    protected function featureOff(): void
    {
        $this->features = [
            'social-login',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::useUserModel(SocialLinkTestUser::class);
        Notification::fake();
        Http::preventStrayRequests();

        $this->signingKey = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        Http::fake([
            self::GOOGLE_CERTS => Http::response($this->jwks()),
        ]);
        config([
            'magic-starter.social.audiences.google' => [self::GOOGLE_CLIENT],
            'magic-starter.social.cache_store' => null,
        ]);

        foreach ([
            'create_users_table',
            'create_personal_access_tokens_table',
            'add_guest_and_phone_fields_to_users_table',
            'add_two_factor_columns_to_users_table',
            'add_deletion_columns_to_users_table',
            'add_suspension_columns_to_users_table',
            'make_password_nullable_on_users_table',
            'create_social_accounts_table',
            ...$this->features === ['social-login'] ? [] : ['create_social_link_confirmations_table'],
        ] as $migration) {
            (require __DIR__ . "/../../database/migrations/{$migration}.php")->up();
        }
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // When the mail goes out
    // ------------------------------------------------------------------

    public function test_a_verified_address_of_an_unclaimable_account_is_mailed_a_link(): void
    {
        $this->freezeSecond();
        $this->makeUser();

        $response = $this->signIn()
            ->assertStatus(409)
            ->assertJsonPath('code', 'social_link_confirmation_required')
            ->assertJsonPath('message', __('magic-starter::social.social_link_confirmation_required'))
            ->assertJsonPath('data.email', self::EMAIL)
            ->assertJsonPath('data.retry_after', 60)
            ->assertJsonPath('data.expires_at', now()->addHour()->toJSON())
            ->assertJsonMissingPath('data.token');

        $this->assertSame(['handle', 'email', 'expires_at', 'retry_after'], array_keys($response->json('data')));
        $this->assertSame(0, SocialAccount::query()->count());
        $this->assertSame(0, DB::table('personal_access_tokens')->count());

        $mail = $this->mail();
        $this->assertInstanceOf(ShouldQueue::class, $mail);
        $this->assertInstanceOf(ShouldBeEncrypted::class, $mail);
        $this->assertSame('google', $mail->provider);
        $this->assertSame(60, $mail->minutes);

        $row = (string) json_encode(DB::table('social_link_confirmations')->sole());
        $this->assertStringNotContainsString($response->json('data.handle'), $row);
        $this->assertStringNotContainsString($this->token($mail->link), $row);
        $this->assertStringNotContainsString($this->token($mail->link), $response->getContent());
    }

    public function test_an_unverified_address_gets_the_same_answer_with_and_without_an_account(): void
    {
        $free = $this->signIn(['email_verified' => false, 'email' => 'free@example.com']);
        $this->makeUser();
        $held = $this->signIn(['email_verified' => false]);

        $free->assertStatus(409)->assertJsonPath('code', 'social_email_unverified');
        $this->assertSame($free->getStatusCode(), $held->getStatusCode());
        $this->assertSame($free->json(), $held->json());
        $this->assertSame(1, SocialLinkTestUser::query()->count());
        Notification::assertNothingSent();
    }

    public function test_a_new_identity_still_gets_its_account_and_token_at_once(): void
    {
        $this->signIn()->assertOk()->assertJsonPath('data.user.email', self::EMAIL);

        Notification::assertNothingSent();
    }

    public function test_an_account_holding_another_identity_of_the_provider_is_refused_as_before(): void
    {
        $this->makeUser()->socialAccounts()->create([
            'provider' => 'google',
            'provider_user_id' => 'another-sub',
            'owner_confirmed' => true,
        ]);

        $this->signIn()->assertStatus(409)->assertJsonPath('code', 'social_email_taken');

        Notification::assertNothingSent();
    }

    public function test_an_account_that_never_proved_its_address_is_refused_as_before(): void
    {
        $this->makeUser([
            'email_verified_at' => null,
            'two_factor_secret' => encrypt('secret'),
            'two_factor_confirmed_at' => now(),
        ]);

        $this->signIn()->assertStatus(409)->assertJsonPath('code', 'social_email_taken');

        Notification::assertNothingSent();
    }

    public function test_a_guest_holding_the_address_is_refused_as_before(): void
    {
        $this->makeUser(['is_guest' => true, 'password' => null]);

        $this->signIn()->assertStatus(409)->assertJsonPath('code', 'social_email_taken');

        Notification::assertNothingSent();
    }

    public function test_an_address_changed_without_a_proof_is_no_longer_proven(): void
    {
        // A second factor keeps the account from being claimed, so only the mail could reach it.
        $user = $this->makeUser([
            'two_factor_secret' => encrypt('secret'),
            'two_factor_confirmed_at' => now(),
        ], 'own@example.com');

        $this->app->make(UpdatesUserProfiles::class)->update($user, ['email' => self::EMAIL]);

        $this->assertNull($user->refresh()->email_verified_at);
        $this->signIn()->assertStatus(409)->assertJsonPath('code', 'social_email_taken');
        Notification::assertNothingSent();
    }

    #[DefineEnvironment('featureOff')]
    public function test_with_the_feature_off_the_answer_and_the_routes_are_as_before(): void
    {
        $this->makeUser();

        $response = $this->signIn()->assertStatus(409);

        $this->assertSame([
            'message' => __('magic-starter::social.social_email_taken'),
            'code' => 'social_email_taken',
        ], $response->json());
        $this->assertFalse(Route::has('magic-starter.social-link.confirm'));
        $this->assertFalse(Schema::hasTable('social_link_confirmations'));
        $this->postJson('/auth/social-link/session', ['handle' => 'x'])->assertNotFound();
        $this->signIn(['email_verified' => false, 'email' => 'free@example.com'])->assertOk();
        Notification::assertNothingSent();
    }

    // ------------------------------------------------------------------
    // Opening the link
    // ------------------------------------------------------------------

    public function test_a_get_of_the_link_changes_nothing(): void
    {
        $this->makeUser();
        $handle = $this->signIn()->json('data.handle');
        $link = $this->mail()->link;

        $this->get($link)
            ->assertOk()
            ->assertSee(__('magic-starter::social.link_page.confirm_button'))
            ->assertSee('method="POST"', false);

        $this->assertSame(0, SocialAccount::query()->count());
        $this->session_($handle)->assertStatus(409)->assertJsonPath('code', 'social_link_unconfirmed');
    }

    public function test_the_link_joins_once_and_only_the_starting_device_gets_the_session(): void
    {
        $user = $this->makeUser();
        $handle = $this->signIn()->json('data.handle');
        $link = $this->mail()->link;

        $this->session_($handle)->assertStatus(409);

        $opened = $this->postJson($link)
            ->assertOk()
            ->assertExactJson(['data' => null, 'message' => __('magic-starter::social.social_link_confirmed')]);
        $this->assertStringNotContainsString('token', $opened->getContent());
        $this->assertSame(0, DB::table('personal_access_tokens')->count());

        $account = SocialAccount::query()->sole();
        $this->assertSame((string) $user->getKey(), (string) $account->user_id);
        $this->assertSame('google-sub-1', $account->provider_user_id);
        $this->assertTrue((bool) $account->owner_confirmed);

        $this->postJson($link)->assertStatus(422)->assertJsonPath('code', 'social_link_invalid');
        $this->assertSame(1, SocialAccount::query()->count());

        $session = $this->session_($handle)
            ->assertOk()
            ->assertJsonPath('data.user.email', self::EMAIL);
        $this->assertNotEmpty($session->json('data.token'));
        $this->assertStringContainsString('no-store', (string) $session->headers->get('Cache-Control'));

        $this->session_($handle)->assertStatus(422)->assertJsonPath('code', 'social_link_handle_invalid');
        // The next sign-in is an ordinary one.
        $this->signIn()->assertOk()->assertJsonPath('data.user.email', self::EMAIL);
    }

    public function test_a_browser_opening_the_api_link_gets_a_page(): void
    {
        $this->makeUser();
        $this->signIn();
        $link = $this->mail()->link;

        $this->post($link)->assertOk()->assertSee(__('magic-starter::social.link_page.done_heading'));
        $this->post($link)->assertStatus(422)->assertSee(__('magic-starter::social.link_page.invalid_heading'));
    }

    public function test_the_page_speaks_the_language_of_the_account(): void
    {
        $this->makeUser(['name' => 'Türkçe']);
        $this->signIn();
        $link = $this->mail()->link;

        $this->post($link)->assertOk()->assertSee(__('magic-starter::social.link_page.done_heading', [], 'tr'));
    }

    public function test_the_second_factor_is_still_asked(): void
    {
        $this->makeUser([
            'two_factor_secret' => encrypt('secret'),
            'two_factor_confirmed_at' => now(),
        ]);
        $handle = $this->signIn()->json('data.handle');
        $this->postJson($this->mail()->link)->assertOk();

        $this->session_($handle)
            ->assertOk()
            ->assertJsonPath('two_factor', true)
            ->assertJsonMissingPath('data.token');
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
    }

    public function test_a_suspended_account_is_refused_and_nothing_is_joined(): void
    {
        $user = $this->makeUser();
        $this->signIn();
        $user->forceFill(['suspended_at' => now()])->save();

        $this->postJson($this->mail()->link)->assertStatus(403)->assertJsonPath('code', 'account_suspended');

        $this->assertSame(0, SocialAccount::query()->count());
    }

    public function test_an_account_suspended_after_the_link_gets_no_session(): void
    {
        $user = $this->makeUser();
        $handle = $this->signIn()->json('data.handle');
        $this->postJson($this->mail()->link)->assertOk();
        $user->forceFill(['suspended_at' => now()])->save();

        $this->session_($handle)->assertStatus(403)->assertJsonPath('code', 'account_suspended');
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
    }

    public function test_a_deleted_account_has_nothing_left_to_join(): void
    {
        $user = $this->makeUser();
        $handle = $this->signIn()->json('data.handle');
        $link = $this->mail()->link;
        $user->delete();

        $this->postJson($link)->assertStatus(422)->assertJsonPath('code', 'social_link_invalid');
        $this->session_($handle)->assertStatus(422);
        $this->assertSame(0, SocialAccount::query()->count());
    }

    public function test_an_identity_linked_to_somebody_else_meanwhile_is_refused(): void
    {
        $this->makeUser();
        $handle = $this->signIn()->json('data.handle');
        $link = $this->mail()->link;
        $this->makeUser(email: 'other@example.com')->socialAccounts()->create([
            'provider' => 'google',
            'provider_user_id' => 'google-sub-1',
            'owner_confirmed' => true,
        ]);

        $this->postJson($link)->assertStatus(409)->assertJsonPath('code', 'social_account_taken');

        $this->assertSame(1, SocialAccount::query()->count());
        $this->session_($handle)->assertStatus(422);
    }

    public function test_an_identity_disconnected_before_the_session_is_taken_gets_none(): void
    {
        $this->makeUser();
        $handle = $this->signIn()->json('data.handle');
        $this->postJson($this->mail()->link)->assertOk();
        SocialAccount::query()->delete();

        $this->session_($handle)->assertStatus(422)->assertJsonPath('code', 'social_link_handle_invalid');
    }

    public function test_a_password_reset_between_mail_and_link_drops_the_confirmation(): void
    {
        $user = $this->makeUser();
        $handle = $this->signIn()->json('data.handle');
        $link = $this->mail()->link;

        $this->postJson('/auth/reset-password', [
            'email' => self::EMAIL,
            'token' => Password::createToken($user),
            'password' => 'Another-123',
            'password_confirmation' => 'Another-123',
        ])->assertOk();

        $this->assertDatabaseCount('social_link_confirmations', 0);
        $this->postJson($link)->assertStatus(422);
        $this->session_($handle)->assertStatus(422);
        $this->assertSame(0, SocialAccount::query()->count());
    }

    public function test_a_password_change_drops_the_confirmation(): void
    {
        $user = $this->makeUser();
        $this->signIn();

        $this->app->make(UpdatesUserPasswords::class)->update($user, [
            'current_password' => self::PASSWORD,
            'password' => 'Another-123',
            'password_confirmation' => 'Another-123',
        ]);

        $this->assertDatabaseCount('social_link_confirmations', 0);
    }

    public function test_an_email_change_drops_the_confirmation(): void
    {
        $user = $this->makeUser();
        $this->signIn();

        $this->app->make(UpdatesUserProfiles::class)->update($user, ['email' => 'moved@example.com']);

        $this->assertDatabaseCount('social_link_confirmations', 0);
    }

    public function test_a_change_written_past_the_model_events_still_ends_the_link(): void
    {
        $this->makeUser();
        $this->signIn();
        SocialLinkTestUser::query()->update(['password' => Hash::make('Another-123')]);

        $this->postJson($this->mail()->link)->assertStatus(422);
        $this->assertSame(0, SocialAccount::query()->count());
    }

    public function test_an_expired_link_joins_nothing(): void
    {
        $this->makeUser();
        $handle = $this->signIn()->json('data.handle');
        $link = $this->mail()->link;
        $this->travel(61)->minutes();

        $this->postJson($link)->assertForbidden();

        $this->assertSame(0, SocialAccount::query()->count());
        $this->session_($handle)->assertStatus(422);
    }

    public function test_a_wrong_token_on_a_signed_url_is_refused(): void
    {
        $this->makeUser();
        $this->signIn();
        $link = $this->mail()->link;

        $this->postJson(str_replace($this->token($link), str_repeat('a', 40), $link))->assertForbidden();
        $this->assertSame(0, SocialAccount::query()->count());
    }

    // ------------------------------------------------------------------
    // Resend and limits
    // ------------------------------------------------------------------

    public function test_a_resend_waits_and_then_mails_a_link_that_replaces_the_first(): void
    {
        $this->freezeSecond();
        $this->makeUser();
        $answer = $this->signIn();
        $handle = $answer->json('data.handle');
        $first = $this->mail()->link;

        $this->resend($handle)
            ->assertStatus(429)
            ->assertHeader('Retry-After', 60)
            ->assertJsonPath('code', 'social_link_resend_too_soon')
            ->assertJsonPath('data.retry_after', 60);
        Notification::assertCount(1);

        $this->travel(60)->seconds();

        $this->resend($handle)
            ->assertStatus(202)
            ->assertJsonPath('data.handle', $handle)
            ->assertJsonPath('data.retry_after', 60)
            ->assertJsonPath('data.expires_at', $answer->json('data.expires_at'));
        Notification::assertCount(2);

        $second = $this->mail()->link;
        $this->postJson($first)->assertStatus(422);
        $this->postJson($second)->assertOk();
        $this->resend($handle)->assertStatus(422)->assertJsonPath('code', 'social_link_handle_invalid');
    }

    public function test_an_unknown_handle_is_refused(): void
    {
        $this->resend('nothing')->assertStatus(422)->assertJsonPath('code', 'social_link_handle_invalid');
        $this->session_('nothing')->assertStatus(422)->assertJsonPath('code', 'social_link_handle_invalid');
    }

    public function test_a_second_sign_in_keeps_one_confirmation_and_moves_it_to_the_new_device(): void
    {
        $this->makeUser();
        $first = $this->signIn()->json('data.handle');
        $second = $this->signIn()->assertJsonPath('code', 'social_link_confirmation_required')->json('data.handle');

        Notification::assertCount(1);
        $this->assertDatabaseCount('social_link_confirmations', 1);

        $this->postJson($this->mail()->link)->assertOk();
        $this->session_($first)->assertStatus(422);
        $this->session_($second)->assertOk();
    }

    public function test_one_address_is_mailed_no_more_than_the_daily_limit(): void
    {
        config(['magic-starter.social_link_confirmation.mails_per_address_per_day' => 1]);
        $this->makeUser();
        $handle = $this->signIn()->json('data.handle');
        $this->travel(61)->seconds();

        $response = $this->resend($handle)->assertStatus(429);

        $this->assertGreaterThan(3600, $response->json('data.retry_after'));
        Notification::assertCount(1);
    }

    public function test_polling_for_the_session_does_not_shut_the_link_out(): void
    {
        $this->makeUser();
        $handle = $this->signIn()->json('data.handle');

        foreach (range(1, 30) as $ignored) {
            $this->session_($handle)->assertStatus(409);
        }

        $this->session_($handle)->assertStatus(429);
        $this->get($this->mail()->link)->assertOk();
        $this->postJson($this->mail()->link)->assertOk();
    }

    public function test_a_sign_in_after_the_confirmation_was_dropped_is_mailed_at_once(): void
    {
        $user = $this->makeUser();
        $this->signIn();
        $user->forceFill(['password' => Hash::make('Another-123')])->save();

        $this->signIn()->assertJsonPath('code', 'social_link_confirmation_required');

        Notification::assertCount(2);
        $this->postJson($this->mail()->link)->assertOk();
    }

    public function test_a_grant_redeemed_after_the_link_was_confirmed_still_reaches_it(): void
    {
        $user = $this->makeUser();
        $confirmations = $this->app->make(SocialLinkConfirmations::class);
        [$confirmation] = $confirmations->start(
            $user,
            new VerifiedIdentity('apple', 'apple-sub-1', self::EMAIL, emailVerified: true),
        );
        $this->postJson($this->mail()->link)->assertOk();

        $confirmations->keepGrant($confirmation, 'refresh-token', 'bundle');

        $account = SocialAccount::query()->sole();
        $this->assertSame('refresh-token', $account->refresh_token);
        $this->assertSame('bundle', $account->client_id);
    }

    public function test_an_apple_grant_waits_with_the_confirmation_and_reaches_the_joined_account(): void
    {
        $this->makeUser();
        $this->fakeApple();
        $handle = $this->signInWithApple()->assertStatus(409)->json('data.handle');

        $this->postJson($this->mail()->link)->assertOk();
        $this->session_($handle)->assertOk();

        $account = SocialAccount::query()->sole();
        $this->assertSame('apple', $account->provider);
        $this->assertSame('apple-refresh-1', $account->refresh_token);
        $this->assertSame(self::APPLE_BUNDLE_ID, $account->client_id);
    }

    // ------------------------------------------------------------------
    // Races and refusals
    // ------------------------------------------------------------------

    public function test_a_reset_between_reading_the_account_and_joining_joins_nothing(): void
    {
        $user = $this->makeUser();
        $this->signIn();
        $link = $this->mail()->link;

        $this->resetAfterTheNextReadOf($user);
        $this->postJson($link)->assertStatus(422)->assertJsonPath('code', 'social_link_invalid');

        $this->assertSame(0, SocialAccount::query()->count());
    }

    public function test_a_reset_between_reading_the_account_and_mailing_again_mails_nothing(): void
    {
        $user = $this->makeUser();
        $handle = $this->signIn()->json('data.handle');
        $this->travel(5)->minutes();

        $this->resetAfterTheNextReadOf($user);
        $this->resend($handle)->assertStatus(422);

        Notification::assertSentOnDemandTimes(SocialLinkConfirmationNotification::class, 1);
    }

    public function test_an_account_deleted_before_a_resend_is_mailed_nothing(): void
    {
        $user = $this->makeUser();
        $handle = $this->signIn()->json('data.handle');
        $this->travel(5)->minutes();
        DB::table('users')->where('id', $user->getKey())->delete();

        $this->resend($handle)->assertStatus(422);

        Notification::assertSentOnDemandTimes(SocialLinkConfirmationNotification::class, 1);
    }

    public function test_an_address_that_moved_on_starts_no_confirmation(): void
    {
        $user = $this->makeUser();
        $identity = new VerifiedIdentity('google', 'google-sub-1', 'old@example.com', emailVerified: true);

        try {
            $this->app->make(SocialLinkConfirmations::class)->start($user, $identity);
            $this->fail('A confirmation was started for an address the account no longer has.');
        } catch (SocialSignInRefused $refusal) {
            $this->assertSame('social_email_taken', $refusal->code());
        }

        $this->assertDatabaseCount('social_link_confirmations', 0);
    }

    public function test_a_browser_code_of_a_dropped_confirmation_is_refused(): void
    {
        $user = $this->makeUser();
        $this->signIn();
        $verifier = str_repeat('v', 64);
        $code = $this->app->make(SocialFlowStore::class)->mintCode(
            challenge: rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            intent: SocialFlowStore::INTENT_LINK_CONFIRMATION,
            confirmationId: (string) DB::table('social_link_confirmations')->value('id'),
        );
        $this->app->make(SocialLinkConfirmations::class)->drop($user);

        $this->postJson('/auth/social/exchange', ['code' => $code, 'code_verifier' => $verifier])
            ->assertStatus(422)
            ->assertJsonPath('code', 'flow_expired');
    }

    public function test_the_page_of_a_confirmation_that_is_gone_says_so(): void
    {
        $this->makeUser();
        $this->signIn();
        $link = $this->mail()->link;
        DB::table('social_link_confirmations')->delete();

        $this->get($link)->assertStatus(422)->assertDontSee('method="POST"', false);
    }

    public function test_an_id_no_confirmation_can_have_is_not_looked_up(): void
    {
        DB::enableQueryLog();

        $this->assertNull($this->app->make(SocialLinkConfirmations::class)->waiting('not-an-id', 'token'));

        // PostgreSQL refuses to compare a uuid key with other text.
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_nothing_fails_before_the_migration_has_run(): void
    {
        $user = $this->makeUser();
        Schema::drop('social_link_confirmations');

        $this->artisan(PruneSocialLinkConfirmationsCommand::NAME)->assertSuccessful();
        $this->app->make(SocialLinkConfirmations::class)->drop($user);

        $this->assertFalse(Schema::hasTable('social_link_confirmations'));
    }

    #[DefineEnvironment('audited')]
    public function test_the_audit_trail_records_neither_the_token_nor_the_handle(): void
    {
        (require __DIR__ . '/../../database/migrations/create_magic_starter_audits_table.php')->up();
        $this->makeUser();
        $handle = $this->signIn()->json('data.handle');
        $link = $this->mail()->link;

        $this->postJson($link)->assertOk();
        $this->session_($handle)->assertOk();

        $trail = (string) json_encode(DB::table('magic_starter_audits')->get());
        $this->assertStringContainsString('social-link', $trail);
        $this->assertStringNotContainsString($this->token($link), $trail);
        $this->assertStringNotContainsString($handle, $trail);
    }

    protected function audited(): void
    {
        $this->features[] = 'audit';
    }

    // ------------------------------------------------------------------
    // The mail and the prune
    // ------------------------------------------------------------------

    public function test_the_mail_names_the_provider_and_says_that_nothing_happens_unasked(): void
    {
        foreach (['en', 'tr'] as $locale) {
            app()->setLocale($locale);
            $mail = (new SocialLinkConfirmationNotification('https://example.test/link', 'github', 60))
                ->toMail(new AnonymousNotifiable);

            $this->assertStringContainsString('GitHub', (string) $mail->subject);
            $this->assertStringContainsString('GitHub', implode(' ', $mail->introLines));
            $this->assertContains(__('magic-starter::mail.social_link.discard'), $mail->outroLines);
            $this->assertSame('https://example.test/link', $mail->actionUrl);
        }
    }

    public function test_with_a_client_the_link_opens_its_confirm_page(): void
    {
        config(['magic-starter.frontend_url' => 'https://app.example.test']);
        $this->makeUser();

        $this->signIn();

        $this->assertStringStartsWith('https://app.example.test/auth/confirm-social-link?', $this->mail()->link);
        parse_str((string) parse_url($this->mail()->link, PHP_URL_QUERY), $query);
        $this->assertSame(['id', 'hash', 'expires', 'signature'], array_keys($query));
        $this->postJson("/auth/social-link/confirm/{$query['id']}/{$query['hash']}?" . http_build_query([
            'expires' => $query['expires'],
            'signature' => $query['signature'],
        ]))->assertOk();
    }

    public function test_the_prune_deletes_the_expired_confirmations(): void
    {
        $this->makeUser();
        $this->signIn();

        $this->artisan(PruneSocialLinkConfirmationsCommand::NAME)->assertSuccessful();
        $this->assertDatabaseCount('social_link_confirmations', 1);

        $this->travel(61)->minutes();
        $this->artisan(PruneSocialLinkConfirmationsCommand::NAME)->assertSuccessful();
        $this->assertDatabaseCount('social_link_confirmations', 0);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $claims
     */
    private function signIn(array $claims = []): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/auth/social/google/token', [
            'id_token' => JWT::encode([
                'iss' => 'https://accounts.google.com',
                'aud' => self::GOOGLE_CLIENT,
                'sub' => 'google-sub-1',
                'email' => self::EMAIL,
                'email_verified' => true,
                // A token is accepted once, so each one differs.
                'iat' => time() - 100 - $this->tokens++,
                'exp' => now()->addDay()->getTimestamp(),
                ...$claims,
            ], $this->signingKey, 'RS256', 'google-key'),
        ]);
    }

    /**
     * Another request resets the account right after this one has read it.
     */
    private function resetAfterTheNextReadOf(SocialLinkTestUser $user): void
    {
        $reset = false;

        SocialLinkTestUser::retrieved(function (SocialLinkTestUser $read) use ($user, &$reset): void {
            if ($reset || ! $read->is($user)) {
                return;
            }

            $reset = true;
            DB::table('users')->where('id', $user->getKey())->update(['remember_token' => 'rotated']);
        });
    }

    private function signInWithApple(): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/auth/social/apple/token', [
            'id_token' => JWT::encode([
                'iss' => 'https://appleid.apple.com',
                'aud' => self::APPLE_BUNDLE_ID,
                'sub' => 'apple-sub-1',
                'email' => self::EMAIL,
                'email_verified' => 'true',
                'nonce' => hash('sha256', 'raw-nonce'),
                'iat' => time() - 10,
                'exp' => time() + 600,
            ], $this->signingKey, 'RS256', 'google-key'),
            'nonce' => 'raw-nonce',
            'authorization_code' => 'apple-code-1',
        ]);
    }

    /**
     * Apple's key set, then the answer to the code, which it redeems once.
     */
    private function fakeApple(): void
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        openssl_pkey_export($key, $pem);
        config([
            'magic-starter.social.providers' => ['google', 'apple'],
            'magic-starter.social.audiences.apple' => [self::APPLE_BUNDLE_ID],
            'magic-starter.social.apple' => [
                'team_id' => 'TEAM123456',
                'key_id' => 'KEY1234567',
                'private_key' => $pem,
                'bundle_id' => self::APPLE_BUNDLE_ID,
                'services_id' => 'com.example.web',
            ],
        ]);

        $this->app->make(AppleProviderFactory::class)->setHttpClient(new Client([
            'handler' => HandlerStack::create(new MockHandler([
                new Response(200, [], (string) json_encode($this->jwks())),
                new Response(200, [], (string) json_encode(['refresh_token' => 'apple-refresh-1'])),
            ])),
        ]));
    }

    private function session_(string $handle): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/auth/social-link/session', ['handle' => $handle]);
    }

    private function resend(string $handle): TestResponse
    {
        return $this->postJson('/auth/social-link/resend', ['handle' => $handle]);
    }

    private function mail(): SocialLinkConfirmationNotification
    {
        return Notification::sent(
            new AnonymousNotifiable,
            SocialLinkConfirmationNotification::class,
            fn ($mail, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === self::EMAIL,
        )->last();
    }

    private function token(string $link): string
    {
        preg_match('#/confirm/[^/]+/([^/?]+)#', $link, $matches);

        return $matches[1];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeUser(array $attributes = [], string $email = self::EMAIL): SocialLinkTestUser
    {
        return SocialLinkTestUser::query()->forceCreate([
            'name' => 'Holder',
            'email' => $email,
            'email_verified_at' => now(),
            'password' => Hash::make(self::PASSWORD),
            ...$attributes,
        ]);
    }

    /**
     * @return array{keys: list<array<string, string>>}
     */
    private function jwks(): array
    {
        $details = openssl_pkey_get_details($this->signingKey);
        $encode = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

        return [
            'keys' => [
                [
                    'kty' => 'RSA',
                    'kid' => 'google-key',
                    'use' => 'sig',
                    'alg' => 'RS256',
                    'n' => $encode($details['rsa']['n']),
                    'e' => $encode($details['rsa']['e']),
                ],
            ],
        ];
    }
}

class SocialLinkTestUser extends Authenticatable implements HasLocalePreference, MustVerifyEmail
{
    use ConditionallyUsesUuids;
    use HasApiTokens;
    use HasSocialAccounts;
    use Notifiable;
    use TwoFactorAuthenticatable;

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

    public function preferredLocale(): ?string
    {
        return $this->getAttribute('name') === 'Türkçe' ? 'tr' : null;
    }

    /**
     * @return Collection<int, \Illuminate\Database\Eloquent\Model>
     */
    public function allTeams(): Collection
    {
        return new Collection;
    }
}
