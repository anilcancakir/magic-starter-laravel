<?php

namespace AnilcanCakir\MagicStarter\Tests\Http\Controllers;

use AnilcanCakir\MagicStarter\Contracts\ResolvesOtpUsers;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Notifications\VerifyEmailNotification;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteTeam;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteTeamInvitation;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteTeamUser;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use AnilcanCakir\MagicStarter\Traits\HasProfilePhoto;
use AnilcanCakir\MagicStarter\Traits\HasTeams;
use AnilcanCakir\MagicStarter\Traits\MustVerifyEmail as VerifiesEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\SanctumServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Registration with `registration.requires_name` on and off, through the
 * package's own route: a nameless account is stored as a one-time code stores one.
 */
final class RegisterWithoutNameTest extends TestCase
{
    private const EMAIL = 'ada.l@example.com';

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
        $app['config']->set('auth.providers.users.model', RegisterWithoutNameTestUser::class);
        $app['config']->set('magic-starter.auth.phone', true);
        $app['config']->set('magic-starter.otp.registration', true);
        $app['config']->set('magic-starter.features', [
            Features::teams(),
            Features::emailVerification(),
            Features::emailOtp(),
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::useUserModel(RegisterWithoutNameTestUser::class);
        MagicStarter::useTeamModel(ConcreteTeam::class);
        MagicStarter::useMembershipModel(ConcreteTeamUser::class);
        MagicStarter::useTeamInvitationModel(ConcreteTeamInvitation::class);

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique()->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('phone')->nullable();
            $table->string('password')->nullable();
            $table->rememberToken();
            $table->string('current_team_id')->nullable();
            $table->string('profile_photo_path', 2048)->nullable();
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

        Notification::fake();
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();

        parent::tearDown();
    }

    public function test_a_name_is_required_by_default(): void
    {
        $this->register()
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);

        $this->assertSame(0, RegisterWithoutNameTestUser::query()->count());
    }

    public function test_a_nameless_registration_answers_the_session_of_a_named_one(): void
    {
        config(['magic-starter.registration.requires_name' => false]);

        $named = $this->register(['name' => 'Grace Hopper', 'email' => 'grace@example.com'])->assertCreated();
        $nameless = $this->register()
            ->assertCreated()
            ->assertJsonPath('data.user.name', 'ada.l')
            ->assertJsonPath('data.user.profile_photo_url', null);

        $this->assertSame($this->shape($named->json()), $this->shape($nameless->json()));
        $this->assertNotEmpty($nameless->json('data.token'));
        Notification::assertSentTo(
            RegisterWithoutNameTestUser::query()->where('email', self::EMAIL)->sole(),
            VerifyEmailNotification::class,
        );
    }

    /**
     * The code sign-up runs beside it, so the two cannot drift apart.
     *
     * @param  'email'|'phone'  $field
     */
    #[DataProvider('identities')]
    public function test_the_account_and_its_personal_team_are_named_as_a_code_sign_up_names_them(
        string $field,
        string $registered,
        string $signedUp,
    ): void {
        config(['magic-starter.registration.requires_name' => false]);

        $this->register(['email' => null, $field => $registered])->assertCreated();
        app(ResolvesOtpUsers::class)->resolve($field, $signedUp, null, new Request);

        $users = RegisterWithoutNameTestUser::query()->orderBy($field)->get();
        $names = $users->map(fn (RegisterWithoutNameTestUser $user): array => [
            $user->getAttribute('name'),
            ConcreteTeam::query()->whereKey($user->getAttribute('current_team_id'))->sole()->getAttribute('name'),
        ]);

        $this->assertCount(2, $names);
        $this->assertSame($names[0], $names[1]);
        $this->assertSame("{$names[0][0]}'s Team", $names[0][1]);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function identities(): array
    {
        return [
            'email' => ['email', 'ada.l@example.com', 'ada.l@example.org'],
            'phone' => ['phone', '+14155552671', '+14155552672'],
        ];
    }

    #[DataProvider('refusedNames')]
    public function test_a_sent_name_is_still_validated(?string $name): void
    {
        config(['magic-starter.registration.requires_name' => false]);

        $this->register(['name' => $name])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);
    }

    /**
     * @return array<string, array{0: string|null}>
     */
    public static function refusedNames(): array
    {
        return [
            'empty' => [''],
            'blank' => ['   '],
            'null' => [null],
            'too long' => [str_repeat('a', 256)],
        ];
    }

    public function test_an_address_in_use_answers_the_same_with_both_settings(): void
    {
        RegisterWithoutNameTestUser::query()->forceCreate([
            'name' => 'Ada',
            'email' => self::EMAIL,
        ]);

        config(['magic-starter.registration.requires_name' => true]);
        $required = $this->register(['name' => 'Someone'])->assertUnprocessable();

        config(['magic-starter.registration.requires_name' => false]);
        $optional = $this->register(['name' => 'Someone'])->assertUnprocessable();
        $nameless = $this->register()->assertUnprocessable();

        $this->assertSame($required->getContent(), $optional->getContent());
        $this->assertSame($required->getContent(), $nameless->getContent());
    }

    public function test_a_nameless_registration_answers_an_invitation(): void
    {
        config(['magic-starter.registration.requires_name' => false]);

        $owner = RegisterWithoutNameTestUser::query()->forceCreate([
            'name' => 'Owner',
            'email' => 'owner@example.com',
        ]);
        $team = ConcreteTeam::query()->create([
            'user_id' => $owner->getKey(),
            'name' => 'Acme',
            'personal_team' => false,
        ]);
        ConcreteTeamInvitation::query()->forceCreate([
            'team_id' => $team->getKey(),
            'email' => self::EMAIL,
            'role' => 'member',
            'token' => 'tok-nameless',
        ]);

        $this->register(['invitation' => 'tok-nameless'])
            ->assertCreated()
            ->assertJsonPath('joined_team.name', 'Acme')
            ->assertJsonPath('data.user.name', 'ada.l');
    }

    /**
     * @param  array<string, mixed>  $input
     * @return TestResponse<\Illuminate\Http\JsonResponse>
     */
    private function register(array $input = []): TestResponse
    {
        return $this->postJson('/auth/register', [
            'email' => self::EMAIL,
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
            ...$input,
        ]);
    }

    /**
     * The keys of a payload at every depth, without its values.
     *
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    private function shape(array $payload): array
    {
        return array_map(fn (mixed $value): mixed => is_array($value) ? $this->shape($value) : null, $payload);
    }
}

final class RegisterWithoutNameTestUser extends Authenticatable implements MustVerifyEmail
{
    use HasApiTokens;
    use HasProfilePhoto;
    use HasTeams;
    use HasUuids;
    use Notifiable;
    use VerifiesEmail;

    protected $table = 'users';

    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
    ];
}
