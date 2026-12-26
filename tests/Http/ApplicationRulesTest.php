<?php

namespace AnilcanCakir\MagicStarter\Tests\Http;

use AnilcanCakir\MagicStarter\Actions\CreateUser;
use AnilcanCakir\MagicStarter\Actions\UpdateUserProfile;
use AnilcanCakir\MagicStarter\Contracts\CreatesUsers;
use AnilcanCakir\MagicStarter\Contracts\UpdatesUserProfiles;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteUser;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use Laravel\Sanctum\SanctumServiceProvider;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * An application adds fields of its own to registration and the profile without replacing the requests.
 */
final class ApplicationRulesTest extends TestCase
{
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
        $app['config']->set('auth.providers.users.model', ConcreteUser::class);
        $app['config']->set('magic-starter.features', []);
    }

    protected function setUp(): void
    {
        parent::setUp();

        self::$received = null;

        foreach (['create_users_table', 'create_personal_access_tokens_table'] as $migration) {
            (require __DIR__ . "/../../database/migrations/{$migration}.php")->up();
        }

        $this->app->bind(CreatesUsers::class, fn (): CreatesUsers => new class extends CreateUser
        {
            public function create(array $input): Authenticatable
            {
                ApplicationRulesTest::receive($input);

                return parent::create($input);
            }
        });

        $this->app->bind(UpdatesUserProfiles::class, fn (): UpdatesUserProfiles => new class extends UpdateUserProfile
        {
            public function update(Authenticatable $user, array $input): void
            {
                ApplicationRulesTest::receive($input);

                parent::update($user, $input);
            }
        });
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function receive(array $input): void
    {
        self::$received = $input;
    }

    public function test_a_registration_carries_the_applications_validated_fields(): void
    {
        MagicStarter::useRegisterRules(fn (Request $request): array => [
            'company' => ['required', 'string', 'max:10'],
        ]);

        $this->postJson('/auth/register', $this->registration())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('company');
        $this->assertNull(self::$received);

        $this->postJson('/auth/register', $this->registration(['company' => 'Acme', 'ignored' => 'x']))
            ->assertCreated();

        $this->assertSame('Acme', self::$received['company']);
        $this->assertArrayNotHasKey('ignored', self::$received);
    }

    public function test_a_profile_save_carries_the_applications_validated_fields(): void
    {
        MagicStarter::useProfileRules(fn (Request $request): array => [
            'company' => ['sometimes', 'required', 'string', 'max:10'],
        ]);
        $user = $this->user();

        $this->actingAs($user, 'sanctum')
            ->putJson('/user/profile', ['company' => 'a company with a long name'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('company');

        $this->actingAs($user, 'sanctum')
            ->putJson('/user/profile', ['name' => 'Ada L', 'company' => 'Acme'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Ada L');

        $this->assertSame('Acme', self::$received['company']);
    }

    #[TestWith(['name'])]
    #[TestWith(['email'])]
    #[TestWith(['password'])]
    #[TestWith(['email_verified_at'])]
    #[TestWith(['invitation'])]
    #[TestWith(['password.*'])]
    #[TestWith(['pass*'])]
    #[TestWith(['*'])]
    public function test_a_key_of_the_package_cannot_be_redefined_on_registration(string $key): void
    {
        MagicStarter::useRegisterRules(fn (): array => [$key => ['nullable']]);

        $this->withoutExceptionHandling();
        $this->expectException(LogicException::class);

        $this->postJson('/auth/register', $this->registration());
    }

    #[TestWith(['password'])]
    #[TestWith(['current_password'])]
    #[TestWith(['code'])]
    #[TestWith(['confirmation_token'])]
    #[TestWith(['phone'])]
    public function test_a_key_of_the_package_cannot_be_redefined_on_the_profile(string $key): void
    {
        MagicStarter::useProfileRules(fn (): array => [$key => ['nullable']]);
        $user = $this->user();

        $this->withoutExceptionHandling();
        $this->expectException(LogicException::class);

        $this->actingAs($user, 'sanctum')->putJson('/user/profile', ['name' => 'Ada L']);
    }

    public function test_a_callback_that_returns_no_array_is_refused(): void
    {
        MagicStarter::useRegisterRules(fn () => null);

        $this->withoutExceptionHandling();
        $this->expectException(InvalidArgumentException::class);

        $this->postJson('/auth/register', $this->registration());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function registration(array $overrides = []): array
    {
        return [
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'password' => 'Password-123',
            'password_confirmation' => 'Password-123',
            ...$overrides,
        ];
    }

    private function user(): ConcreteUser
    {
        return ConcreteUser::query()->create([
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'password' => Hash::make('Password-123'),
        ]);
    }
}
