<?php

namespace AnilcanCakir\MagicStarter\Tests\Http;

use AnilcanCakir\MagicStarter\Http\Requests\Concerns\ConfirmsIdentity;
use AnilcanCakir\MagicStarter\Http\Requests\ConfirmTwoFactorRequest;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use AnilcanCakir\MagicStarter\Traits\TwoFactorAuthenticatable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route as Routes;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\SanctumServiceProvider;

/**
 * A signed-in request that proves who is asking, by a password or a code, is an
 * attempt at that proof, so every such route spends one budget of the account.
 */
final class IdentityCheckLimitTest extends TestCase
{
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

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $app['config']->set('auth.providers.users.model', IdentityCheckLimitTestUser::class);
        $app['config']->set('magic-starter.models.user', IdentityCheckLimitTestUser::class);
        $app['config']->set('magic-starter.features', [
            'device-code',
            'sessions',
            'social-login',
            'two-factor-authentication',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::useUserModel(IdentityCheckLimitTestUser::class);

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();

        parent::tearDown();
    }

    public function test_every_route_that_checks_a_proof_spends_the_budget_of_the_account(): void
    {
        $unlimited = [];
        $checked = 0;

        foreach (Routes::getRoutes() as $route) {
            if (! $this->checksAProof($route)) {
                continue;
            }

            $checked++;
            $limits = array_intersect($route->gatherMiddleware(), [
                'throttle:magic-starter-identity-check',
                'throttle:magic-starter-device-approve',
            ]);

            if ($limits === []) {
                $unlimited[] = implode('|', $route->methods()) . ' ' . $route->uri();
            }
        }

        $this->assertSame([], $unlimited);
        $this->assertGreaterThanOrEqual(11, $checked);
    }

    public function test_the_attempts_of_one_account_add_up_over_the_routes_and_the_addresses(): void
    {
        $ada = $this->makeUser('ada@example.com');
        $grace = $this->makeUser('grace@example.com');

        foreach (range(1, 10) as $attempt) {
            $this->attempt($ada, $attempt % 2 === 0 ? '/two-factor-recovery-codes/show' : '/two-factor-authentication', "203.0.113.{$attempt}")
                ->assertUnprocessable();
        }

        $this->attempt($ada, '/two-factor-recovery-codes/show', '203.0.113.99')->assertTooManyRequests();
        $this->attempt($grace, '/two-factor-recovery-codes/show', '203.0.113.99')->assertUnprocessable();
    }

    public function test_an_account_has_thirty_attempts_an_hour(): void
    {
        $ada = $this->makeUser('ada@example.com');

        foreach (range(1, 30) as $attempt) {
            $this->attempt($ada, '/two-factor-recovery-codes/show')->assertUnprocessable();

            if ($attempt % 10 === 0) {
                $this->travel(61)->seconds();
            }
        }

        $this->attempt($ada, '/two-factor-recovery-codes/show')->assertTooManyRequests();
    }

    /**
     * Whether the action takes a form request that confirms the caller's identity or a code of theirs.
     */
    private function checksAProof(Route $route): bool
    {
        foreach ($route->signatureParameters() as $parameter) {
            $type = $parameter->getType();
            $class = $type instanceof \ReflectionNamedType ? $type->getName() : '';

            if (
                is_a($class, ConfirmTwoFactorRequest::class, true) ||
                (class_exists($class) && in_array(ConfirmsIdentity::class, class_uses_recursive($class), true))
            ) {
                return true;
            }
        }

        return false;
    }

    private function makeUser(string $email): IdentityCheckLimitTestUser
    {
        return IdentityCheckLimitTestUser::query()->forceCreate([
            'name' => 'Ada',
            'email' => $email,
            'password' => Hash::make('Password-123'),
        ]);
    }

    /**
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function attempt(IdentityCheckLimitTestUser $user, string $path, string $address = '203.0.113.7'): TestResponse
    {
        return $this->actingAs($user, 'sanctum')
            ->withServerVariables(['REMOTE_ADDR' => $address])
            ->postJson($path, ['password' => 'Wrong-Password-123']);
    }
}

final class IdentityCheckLimitTestUser extends Authenticatable
{
    use HasApiTokens;
    use HasUuids;
    use TwoFactorAuthenticatable;

    protected $table = 'users';
}
