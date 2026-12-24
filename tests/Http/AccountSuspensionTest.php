<?php

namespace AnilcanCakir\MagicStarter\Tests\Http;

use AnilcanCakir\MagicStarter\Contracts\LiftsSuspensions;
use AnilcanCakir\MagicStarter\Contracts\SuspendsUsers;
use AnilcanCakir\MagicStarter\Enums\SuspensionReason;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteAdminUser;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteTeam;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteTeamInvitation;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\SanctumServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A suspended account keeps its sign-in and is refused everywhere behind it, except on the
 * routes the host keeps open.
 */
final class AccountSuspensionTest extends TestCase
{
    private const PASSWORD = 'A-long-Password-1';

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
     * The routes and the alias register when the provider boots, so the features are set before it.
     *
     * @param  \Illuminate\Foundation\Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $app['config']->set('magic-starter.features', [
            Features::suspensions(),
            Features::teams(),
            Features::sessions(),
            Features::notifications(),
            Features::twoFactorAuthentication(),
            Features::signInHandoff(),
            Features::emailVerification(),
            Features::newsletterSubscription(),
            Features::emailOtp(),
            Features::support(),
        ]);
        $app['config']->set('auth.providers.users.model', ConcreteAdminUser::class);
        $app['config']->set('magic-starter.models.user', ConcreteAdminUser::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::useUserModel(ConcreteAdminUser::class);

        foreach ([
            'create_users_table.php',
            'create_personal_access_tokens_table.php',
            'add_two_factor_columns_to_users_table.php',
            'add_deletion_columns_to_users_table.php',
            'create_teams_table.php',
            'create_team_user_table.php',
            'create_team_invitations_table.php',
            'create_push_devices_table.php',
            'add_suspension_columns_to_users_table.php',
        ] as $file) {
            (require __DIR__ . '/../../database/migrations/' . $file)->up();
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_guest')->default(false);
            $table->string('current_team_id')->nullable();
        });
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // The refusal
    // ------------------------------------------------------------------

    public function test_the_refusal_names_the_reason_the_end_and_the_appeal_address(): void
    {
        Carbon::setTestNow('2030-01-10 12:00:00');
        config(['magic-starter.suspensions.appeal_url' => 'https://example.test/appeal']);
        $member = $this->member();
        $this->suspend($member, ['until' => '2030-02-01 08:30:00']);

        $this->as($member)->getJson('/teams')
            ->assertForbidden()
            ->assertExactJson([
                'code' => 'account_suspended',
                'reason' => 'spam',
                'message' => 'Your account is suspended for sending spam.',
                'until' => '2030-02-01T08:30:00Z',
                'appeal_url' => 'https://example.test/appeal',
            ]);
    }

    public function test_a_suspension_without_an_end_or_an_appeal_address_sends_null_for_both(): void
    {
        $member = $this->member();
        $this->suspend($member);

        $this->as($member)->getJson('/teams')
            ->assertForbidden()
            ->assertJsonPath('until', null)
            ->assertJsonPath('appeal_url', null)
            ->assertJsonStructure(['code', 'reason', 'message', 'until', 'appeal_url']);
    }

    public function test_the_sentence_follows_the_locale_of_the_request(): void
    {
        $member = $this->member();
        $this->suspend($member);
        $this->app->setLocale('tr');

        $this->as($member)->getJson('/teams')
            ->assertForbidden()
            ->assertJsonPath('reason', 'spam')
            ->assertJsonPath('message', 'Hesabınız istenmeyen içerik gönderdiği için askıya alındı.');
    }

    public function test_a_reason_the_app_no_longer_has_still_refuses_with_a_general_sentence(): void
    {
        $member = $this->member();
        $this->suspend($member);
        DB::table('users')->where('id', $member->getKey())->update(['suspension_reason' => 'retired']);

        $this->as($member)->getJson('/teams')
            ->assertForbidden()
            ->assertJsonPath('reason', 'retired')
            ->assertJsonPath('message', 'Your account is suspended.');
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function signedInRoutes(): array
    {
        return [
            'teams' => ['GET', '/teams'],
            'team create' => ['POST', '/teams'],
            'team delete' => ['DELETE', '/teams/some-team'],
            'team member removal' => ['DELETE', '/teams/some-team/members/some-user'],
            'invitation accept' => ['POST', '/invitations/some-token/accept'],
            'profile' => ['PUT', '/user/profile'],
            'password' => ['PUT', '/user/password'],
            'sessions' => ['GET', '/sessions'],
            'notifications' => ['GET', '/notifications'],
            'two factor' => ['POST', '/two-factor-authentication'],
            'handoff mint' => ['POST', '/auth/handoff'],
            'verification mail' => ['POST', '/email/verification-notification'],
            'newsletter' => ['GET', '/user/newsletter'],
            'support desk' => ['GET', '/support/conversations'],
        ];
    }

    #[DataProvider('signedInRoutes')]
    public function test_a_suspended_account_reaches_no_signed_in_group(string $method, string $uri): void
    {
        $member = $this->member();
        $this->suspend($member);

        $this->as($member)->json($method, $uri)
            ->assertForbidden()
            ->assertJsonPath('code', 'account_suspended')
            ->assertJsonPath('reason', 'spam');
    }

    public function test_a_request_without_a_caller_is_unauthenticated_and_told_nothing(): void
    {
        $this->suspend($this->member());

        $this->getJson('/teams')->assertUnauthorized()->assertJsonMissingPath('code');
    }

    public function test_another_account_is_not_affected(): void
    {
        $this->suspend($this->member());

        $this->as($this->member('other@example.test'))->getJson('/teams')->assertOk();
    }

    // ------------------------------------------------------------------
    // The routes that stay open
    // ------------------------------------------------------------------

    public function test_the_account_reads_who_it_is_and_why_it_is_suspended(): void
    {
        $member = $this->member();
        $this->suspend($member, ['note' => 'Reported by three people.']);

        $response = $this->as($member)->getJson('/auth/user')
            ->assertOk()
            ->assertJsonPath('data.id', $member->getKey())
            ->assertJsonPath('data.suspension', [
                'reason' => 'spam',
                'message' => 'Your account is suspended for sending spam.',
                'until' => null,
                'appeal_url' => null,
            ]);

        $this->assertStringNotContainsString('Reported by three people.', (string) $response->getContent());
    }

    public function test_an_account_without_a_suspension_carries_no_key(): void
    {
        $this->as($this->member())->getJson('/auth/user')
            ->assertOk()
            ->assertJsonMissingPath('data.suspension');
    }

    public function test_the_account_signs_out(): void
    {
        $member = $this->member();
        $this->suspend($member);

        $this->as($member)->postJson('/auth/logout')->assertSuccessful();

        $this->assertSame(0, $member->tokens()->count());
    }

    public function test_the_account_schedules_its_deletion_and_takes_it_back_by_signing_in(): void
    {
        $member = $this->member();
        $this->suspend($member);

        $this->as($member)->deleteJson('/user', ['password' => self::PASSWORD])->assertSuccessful();
        $this->assertNotNull($member->refresh()->getAttribute('deletion_scheduled_at'));

        $this->signIn($member)->assertOk();

        $this->assertNull($member->refresh()->getAttribute('deletion_scheduled_at'));
        $this->as($member)->getJson('/teams')->assertJsonPath('code', 'account_suspended');
    }

    public function test_the_step_up_a_deletion_may_need_is_not_refused(): void
    {
        $member = $this->member();
        $this->suspend($member);

        $this->as($member)->postJson('/user/confirm-identity', [])->assertUnprocessable();
    }

    public function test_the_app_keeps_a_route_of_its_own_open_by_name(): void
    {
        Route::get('/export', static fn () => response()->json(['exported' => true]))
            ->middleware(['auth:sanctum', 'not-suspended'])
            ->name('account.export');
        $member = $this->member();
        $this->suspend($member);

        $this->as($member)->getJson('/export')->assertForbidden();

        config(['magic-starter.suspensions.open_routes' => ['account.*']]);

        $this->as($member)->getJson('/export')->assertOk();
        $this->as($member)->getJson('/auth/user')->assertForbidden();
    }

    public function test_a_published_block_without_the_open_routes_keeps_the_default_ones(): void
    {
        config(['magic-starter.suspensions' => ['reasons' => SuspensionReason::class]]);
        $member = $this->member();
        $this->suspend($member);

        $this->as($member)->getJson('/auth/user')
            ->assertOk()
            ->assertJsonPath('data.suspension.appeal_url', null);
        $this->as($member)->getJson('/teams')->assertForbidden();
        $this->as($member)->deleteJson('/user', ['password' => self::PASSWORD])->assertSuccessful();
        $this->as($member)->postJson('/auth/logout')->assertSuccessful();
    }

    public function test_an_empty_list_of_open_routes_closes_every_route(): void
    {
        config(['magic-starter.suspensions.open_routes' => []]);
        $member = $this->member();
        $this->suspend($member);

        $this->as($member)->getJson('/auth/user')->assertForbidden();
        $this->as($member)->postJson('/auth/logout')->assertForbidden();
    }

    public function test_the_owner_of_a_shared_team_gets_out_where_the_app_opens_the_team_routes(): void
    {
        MagicStarter::useTeamModel(SharedTeam::class);
        $owner = $this->member();
        $other = $this->member('other@example.test');
        [$first, $second] = [$this->sharedTeam($owner, $other), $this->sharedTeam($owner, $other)];
        $this->suspend($owner);

        $this->as($owner)->deleteJson('/user', ['password' => self::PASSWORD])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'owns_shared_teams');
        $this->as($owner)->deleteJson("/teams/{$first->getKey()}")->assertForbidden();

        config(['magic-starter.suspensions.open_routes' => [
            ...config('magic-starter.suspensions.open_routes'),
            'magic-starter.teams.destroy',
            'magic-starter.teams.members.destroy',
        ]]);

        $this->as($owner)->deleteJson("/teams/{$first->getKey()}")->assertOk();
        $this->as($owner)->deleteJson("/teams/{$second->getKey()}/members/{$other->getKey()}")->assertOk();
        $this->as($owner)->deleteJson('/user', ['password' => self::PASSWORD])->assertAccepted();
    }

    // ------------------------------------------------------------------
    // The end
    // ------------------------------------------------------------------

    public function test_a_lifted_account_passes_again(): void
    {
        $member = $this->member();
        $this->suspend($member);
        $this->as($member)->getJson('/teams')->assertForbidden();

        $this->app->make(LiftsSuspensions::class)->lift($this->staff(), $member);

        $this->as($member)->getJson('/teams')->assertOk();
        $this->as($member)->getJson('/auth/user')->assertOk()->assertJsonMissingPath('data.suspension');
    }

    public function test_the_end_passes_without_a_job(): void
    {
        Carbon::setTestNow('2030-01-10 12:00:00');
        $member = $this->member();
        $this->suspend($member, ['until' => '2030-01-11 12:00:00']);

        Carbon::setTestNow('2030-01-11 11:59:59');
        $this->as($member)->getJson('/teams')->assertForbidden();

        Carbon::setTestNow('2030-01-11 12:00:00');
        $this->as($member)->getJson('/teams')->assertOk();
        $this->as($member)->getJson('/auth/user')->assertOk()->assertJsonMissingPath('data.suspension');
    }

    // ------------------------------------------------------------------
    // Ways around it
    // ------------------------------------------------------------------

    public function test_a_sign_in_form_tells_nobody_that_an_account_is_suspended(): void
    {
        $member = $this->member();
        $wrong = ['email' => $member->email, 'password' => 'wrong-password'];
        $before = $this->postJson('/auth/login', $wrong);

        $this->suspend($member);
        $after = $this->postJson('/auth/login', $wrong);
        $unknown = $this->postJson('/auth/login', ['email' => 'nobody@example.test', 'password' => 'wrong-password']);

        $this->assertSame($before->getStatusCode(), $after->getStatusCode());
        $this->assertSame($before->json(), $after->json());
        $this->assertSame($unknown->getStatusCode(), $after->getStatusCode());
        $this->assertSame($unknown->json(), $after->json());
    }

    public function test_a_new_token_is_issued_and_refused_like_the_old_one(): void
    {
        $member = $this->member();
        $this->suspend($member);

        $token = (string) $this->signIn($member)
            ->assertOk()
            ->assertJsonPath('data.user.suspension.reason', 'spam')
            ->json('data.token');

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/teams')
            ->assertForbidden()
            ->assertJsonPath('code', 'account_suspended');
    }

    public function test_an_invitation_does_not_bring_the_account_into_a_team(): void
    {
        $member = $this->member();
        $team = ConcreteTeam::query()->create([
            'name' => 'Shared',
            'personal_team' => false,
            'user_id' => $this->staff()->getKey(),
        ]);
        ConcreteTeamInvitation::query()->forceCreate([
            'team_id' => $team->getKey(),
            'email' => $member->email,
            'role' => 'member',
            'token' => 'invited',
        ]);
        $this->suspend($member);

        $this->as($member)->postJson('/invitations/invited/accept')
            ->assertForbidden()
            ->assertJsonPath('code', 'account_suspended');

        $this->assertSame(0, DB::table('team_user')->where('user_id', $member->getKey())->count());
    }

    public function test_the_alias_refuses_the_broadcast_channels_of_the_app(): void
    {
        Broadcast::routes(['middleware' => ['auth:sanctum', 'not-suspended']]);
        $member = $this->member();

        $this->as($member)->postJson('/broadcasting/auth', ['channel_name' => 'private-room.1'])->assertOk();
        $this->suspend($member);

        $this->as($member)->postJson('/broadcasting/auth', ['channel_name' => 'private-room.1'])
            ->assertForbidden()
            ->assertJsonPath('code', 'account_suspended');
    }

    public function test_the_alias_reads_the_caller_after_the_authentication_whatever_the_order(): void
    {
        Route::get('/feed', static fn () => response()->json(['read' => true]))
            ->middleware(['not-suspended', 'auth:sanctum']);
        $member = $this->member();
        $this->suspend($member);

        $this->as($member)->getJson('/feed')
            ->assertForbidden()
            ->assertJsonPath('code', 'account_suspended');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function member(string $email = 'member@example.test'): ConcreteAdminUser
    {
        return ConcreteAdminUser::query()->create([
            'name' => 'Member',
            'email' => $email,
            'password' => bcrypt(self::PASSWORD),
        ]);
    }

    private function sharedTeam(ConcreteAdminUser $owner, ConcreteAdminUser $other): SharedTeam
    {
        $team = SharedTeam::query()->create([
            'name' => 'Shared',
            'personal_team' => false,
            'user_id' => $owner->getKey(),
        ]);
        $team->users()->attach($other->getKey(), ['role' => 'member']);

        return $team;
    }

    private function staff(): ConcreteAdminUser
    {
        return ConcreteAdminUser::query()->firstOrCreate(['email' => 'staff@example.test'], [
            'name' => 'Staff',
            'password' => bcrypt(self::PASSWORD),
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function suspend(ConcreteAdminUser $member, array $input = []): void
    {
        $this->app->make(SuspendsUsers::class)->suspend($this->staff(), $member, ['reason' => 'spam', ...$input]);
    }

    /**
     * The next request as the member, with a token of its own and no caller cached from the last one.
     */
    private function as(ConcreteAdminUser $member): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($member->createToken('phone')->plainTextToken);
    }

    private function signIn(ConcreteAdminUser $member): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/auth/login', ['email' => $member->email, 'password' => self::PASSWORD]);
    }
}

/**
 * A team that can be deleted: Eloquent derives the foreign key of its invitations from the class name.
 */
final class SharedTeam extends ConcreteTeam
{
    public function getForeignKey(): string
    {
        return 'team_id';
    }
}
