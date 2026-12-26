<?php

namespace AnilcanCakir\MagicStarter\Tests\Http\Controllers;

use AnilcanCakir\MagicStarter\Contracts\AcceptsTeamInvitations;
use AnilcanCakir\MagicStarter\Contracts\CreatesUsers;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Http\Controllers\AuthController;
use AnilcanCakir\MagicStarter\Listeners\CreatePersonalTeamListener;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Notifications\VerifyEmailNotification;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteTeam;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteTeamInvitation;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteTeamUser;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use AnilcanCakir\MagicStarter\Traits\HasTeams;
use AnilcanCakir\MagicStarter\Traits\MustVerifyEmail;
use Illuminate\Auth\Authenticatable as AuthenticatableTrait;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Contracts\Auth\MustVerifyEmail as MustVerifyEmailContract;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\Access\Authorizable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;

/**
 * Registration that answers a team invitation: the invited address is verified
 * by the link it came through, and the new account lands in the inviting team.
 */
final class RegisterWithInvitationTest extends TestCase
{
    private ConcreteTeam $team;

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::reset();
        MagicStarter::useUserModel(RegisterWithInvitationTestUser::class);
        MagicStarter::useTeamModel(ConcreteTeam::class);
        MagicStarter::useMembershipModel(ConcreteTeamUser::class);
        MagicStarter::useTeamInvitationModel(ConcreteTeamInvitation::class);

        config([
            'database.default' => 'testing',
            'database.connections.testing' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
            'auth.providers.users.model' => RegisterWithInvitationTestUser::class,
            'magic-starter.features' => [
                Features::teams(),
                Features::emailVerification(),
            ],
        ]);

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->nullable()->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password')->nullable();
            $table->string('locale')->default('en');
            $table->string('timezone')->default('UTC');
            $table->string('current_team_id')->nullable();
            $table->timestamps();
        });

        Schema::create('teams', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('name');
            $table->boolean('personal_team')->default(false);
            $table->string('profile_photo_path', 2048)->nullable();
            $table->timestamps();
        });

        Schema::create('team_user', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('team_id');
            $table->uuid('user_id');
            $table->string('role')->nullable();
            $table->timestamps();
        });

        Schema::create('team_invitations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('team_id');
            $table->string('email');
            $table->string('role')->nullable()->default('member');
            $table->string('token')->unique();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        // The provider wires this listener only when teams is on at boot, which
        // is before setUp sets the features.
        Event::listen(Registered::class, CreatePersonalTeamListener::class);

        Route::post('/register', [AuthController::class, 'register']);

        $owner = RegisterWithInvitationTestUser::query()->forceCreate([
            'name' => 'Owner',
            'email' => 'owner@example.com',
            'password' => Hash::make('Password123'),
        ]);

        $this->team = ConcreteTeam::query()->create([
            'user_id' => $owner->id,
            'name' => 'Acme',
            'personal_team' => false,
        ]);

        Notification::fake();
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();

        parent::tearDown();
    }

    public function test_a_matching_invitation_verifies_the_email_and_joins_the_team(): void
    {
        $this->invite('invitee@example.com', 'tok-match');

        $response = $this->register('invitee@example.com', ['invitation' => 'tok-match'])
            ->assertCreated()
            ->assertJsonPath('joined_team.id', (string) $this->team->id)
            ->assertJsonPath('joined_team.name', 'Acme')
            ->assertJsonPath('data.user.current_team.id', (string) $this->team->id);

        $user = $this->registeredUser('invitee@example.com');

        $this->assertNotNull($user->email_verified_at);
        Notification::assertNotSentTo($user, VerifyEmailNotification::class);
        $this->assertTrue($this->team->users()->whereKey($user->id)->exists());
        $this->assertSame((string) $this->team->id, (string) $user->current_team_id);
        $this->assertSame(0, ConcreteTeamInvitation::query()->count());
        $this->assertSame(['data', 'message', 'joined_team'], array_keys($response->json()));
    }

    /**
     * An address born verified is announced the way a provider-vouched one is,
     * so whatever waits on a verified address (the support desk's linking)
     * runs for it; an ordinary registration announces nothing of the kind.
     */
    public function test_only_a_matching_invitation_announces_the_verified_address(): void
    {
        $verified = [];
        Event::listen(Verified::class, function (Verified $event) use (&$verified): void {
            $verified[] = $event->user->getAttribute('email');
        });
        $this->invite('invitee@example.com', 'tok-announce');

        $this->register('invitee@example.com', ['invitation' => 'tok-announce'])->assertCreated();
        $this->register('stranger@example.com', ['invitation' => 'tok-unknown'])->assertCreated();

        $this->assertSame(['invitee@example.com'], $verified);
    }

    public function test_with_a_sign_up_that_waits_only_a_matching_invitation_keeps_its_session(): void
    {
        config(['magic-starter.features' => [Features::teams(), Features::pendingSignUp()]]);
        (require __DIR__ . '/../../../database/migrations/create_pending_sign_ups_table.php')->up();
        $this->invite('invitee@example.com', 'tok-wait');

        // An address an account holds gets no link, so no route the feature registers at boot is needed.
        $this->register('owner@example.com', ['invitation' => 'tok-wait'])
            ->assertStatus(202)
            ->assertJsonMissingPath('data.token');
        $this->register('invitee@example.com', ['invitation' => 'tok-wait'])
            ->assertCreated()
            ->assertJsonPath('joined_team.name', 'Acme');
    }

    public function test_where_only_the_phone_signs_in_an_invited_email_is_not_read(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('phone')->nullable()->unique();
        });
        config(['magic-starter.auth.email' => false, 'magic-starter.auth.phone' => true]);
        $this->invite('invitee@example.com', 'tok-phone');

        $this->register('invitee@example.com', ['invitation' => 'tok-phone', 'phone' => '+905551112233'])
            ->assertCreated()
            ->assertJsonMissingPath('joined_team');
    }

    public function test_the_email_match_ignores_case(): void
    {
        $this->invite('Invitee@Example.COM', 'tok-case');

        $this->register('INVITEE@example.com', ['invitation' => 'tok-case'])
            ->assertCreated()
            ->assertJsonPath('joined_team.id', (string) $this->team->id);

        $this->assertNotNull($this->registeredUser('invitee@example.com')->email_verified_at);
    }

    public function test_a_different_email_registers_as_usual(): void
    {
        $this->invite('invitee@example.com', 'tok-other');

        $this->register('someone@example.com', ['invitation' => 'tok-other'])
            ->assertCreated()
            ->assertJsonMissingPath('joined_team');

        $this->assertRegisteredAsUsual('someone@example.com');
        $this->assertSame(1, ConcreteTeamInvitation::query()->count());
    }

    public function test_an_expired_invitation_registers_as_usual(): void
    {
        $this->invite('invitee@example.com', 'tok-expired', expiresAt: now()->subDay());

        $this->register('invitee@example.com', ['invitation' => 'tok-expired'])
            ->assertCreated()
            ->assertJsonMissingPath('joined_team');

        $this->assertRegisteredAsUsual('invitee@example.com');
    }

    public function test_an_unknown_token_registers_as_usual(): void
    {
        $this->register('invitee@example.com', ['invitation' => 'tok-nowhere'])
            ->assertCreated()
            ->assertJsonMissingPath('joined_team');

        $this->assertRegisteredAsUsual('invitee@example.com');
    }

    public function test_a_refused_join_still_registers_and_keeps_the_invitation(): void
    {
        $this->app->instance(AcceptsTeamInvitations::class, new class implements AcceptsTeamInvitations
        {
            public function accept(AuthenticatableContract $user, Model $invitation): void
            {
                throw ValidationException::withMessages([
                    'team' => 'The team is full.',
                ]);
            }
        });

        $this->invite('invitee@example.com', 'tok-full');

        $this->register('invitee@example.com', ['invitation' => 'tok-full'])
            ->assertCreated()
            ->assertJsonMissingPath('joined_team');

        $user = $this->registeredUser('invitee@example.com');

        $this->assertNotNull($user->email_verified_at);
        Notification::assertNotSentTo($user, VerifyEmailNotification::class);
        $this->assertFalse($this->team->users()->whereKey($user->id)->exists());
        $this->assertNotSame((string) $this->team->id, (string) $user->current_team_id);
        $this->assertSame(1, ConcreteTeamInvitation::query()->count());
    }

    public function test_the_field_is_ignored_without_the_teams_feature(): void
    {
        config([
            'magic-starter.features' => [
                Features::emailVerification(),
            ],
        ]);

        $this->invite('invitee@example.com', 'tok-off');

        $this->register('invitee@example.com', ['invitation' => 'tok-off'])
            ->assertCreated()
            ->assertJsonMissingPath('joined_team');

        $this->assertRegisteredAsUsual('invitee@example.com');
        $this->assertSame(1, ConcreteTeamInvitation::query()->count());
    }

    public function test_a_request_supplied_verified_timestamp_is_never_honoured(): void
    {
        config([
            'magic-starter.features' => [
                Features::teams(),
                Features::emailVerification(),
                Features::extendedProfile(),
            ],
        ]);

        $this->invite('invitee@example.com', 'tok-forged');

        $this->register('someone@example.com', [
            'invitation' => 'tok-forged',
            'email_verified_at' => now()->toDateTimeString(),
        ])->assertCreated()->assertJsonMissingPath('joined_team');

        $this->register('plain@example.com', [
            'email_verified_at' => now()->toDateTimeString(),
        ])->assertCreated();

        $this->assertRegisteredAsUsual('someone@example.com');
        $this->assertRegisteredAsUsual('plain@example.com');
    }

    public function test_a_host_creator_that_ignores_the_verified_timestamp_leaves_the_email_unverified(): void
    {
        $this->app->bind(CreatesUsers::class, fn (): CreatesUsers => new class implements CreatesUsers
        {
            public function create(array $input): AuthenticatableContract
            {
                return RegisterWithInvitationTestUser::query()->create([
                    'name' => $input['name'],
                    'email' => $input['email'],
                    'password' => Hash::make($input['password']),
                ]);
            }
        });

        $this->invite('invitee@example.com', 'tok-host');

        $this->register('invitee@example.com', ['invitation' => 'tok-host'])
            ->assertCreated()
            ->assertJsonPath('joined_team.id', (string) $this->team->id);

        $this->assertNull($this->registeredUser('invitee@example.com')->email_verified_at);
    }

    private function invite(string $email, string $token, mixed $expiresAt = null): void
    {
        ConcreteTeamInvitation::query()->forceCreate([
            'team_id' => $this->team->id,
            'email' => $email,
            'role' => 'member',
            'token' => $token,
            'expires_at' => $expiresAt,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return TestResponse<\Illuminate\Http\JsonResponse>
     */
    private function register(string $email, array $extra = []): TestResponse
    {
        return $this->postJson('/register', [
            'name' => 'Invitee Person',
            'email' => $email,
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
            ...$extra,
        ]);
    }

    private function registeredUser(string $email): RegisterWithInvitationTestUser
    {
        return RegisterWithInvitationTestUser::query()->where('email', $email)->firstOrFail();
    }

    private function assertRegisteredAsUsual(string $email): void
    {
        $user = $this->registeredUser($email);

        $this->assertNull($user->email_verified_at);
        Notification::assertSentTo($user, VerifyEmailNotification::class);
        $this->assertFalse($this->team->users()->whereKey($user->id)->exists());
        $this->assertNotSame((string) $this->team->id, (string) $user->current_team_id);
    }
}

/**
 * A verifiable user whose `$fillable` mirrors the published User stub, so a
 * verified timestamp or a current team written by mass assignment is dropped.
 *
 * @property string $id
 * @property \Illuminate\Support\Carbon|null $email_verified_at
 * @property string|null $current_team_id
 */
final class RegisterWithInvitationTestUser extends Model implements AuthenticatableContract, MustVerifyEmailContract
{
    use AuthenticatableTrait;
    use Authorizable;
    use HasTeams;
    use HasUuids;
    use MustVerifyEmail;
    use Notifiable;

    protected $table = 'users';

    protected $fillable = [
        'name',
        'email',
        'password',
        'locale',
        'timezone',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
        ];
    }
}
