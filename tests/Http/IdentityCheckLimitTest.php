<?php

namespace AnilcanCakir\MagicStarter\Tests\Http;

use AnilcanCakir\MagicStarter\Http\Controllers\HandoffController;
use AnilcanCakir\MagicStarter\Http\Requests\Concerns\ConfirmsIdentity;
use AnilcanCakir\MagicStarter\Http\Requests\ConfirmTwoFactorRequest;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use AnilcanCakir\MagicStarter\Traits\TwoFactorAuthenticatable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route as Routes;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\SanctumServiceProvider;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * A signed-in request that proves who is asking, by a password or a code, is an
 * attempt at that proof, so every such route spends one budget of the session
 * and a wider one of the account.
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

    public function test_every_route_that_checks_a_proof_has_a_limit(): void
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

    public function test_the_attempts_of_one_session_add_up_over_the_routes_and_the_addresses(): void
    {
        $token = $this->signIn($this->makeUser('ada@example.com'));

        foreach (range(1, 10) as $attempt) {
            $this->attempt($token, $attempt % 2 === 0 ? '/two-factor-recovery-codes/show' : '/two-factor-authentication', "203.0.113.{$attempt}")
                ->assertUnprocessable();
        }

        $this->attempt($token, '/two-factor-recovery-codes/show', '203.0.113.99')->assertTooManyRequests();
    }

    /**
     * Whoever holds one session must not be able to keep the owner from ending it.
     */
    public function test_a_session_that_used_its_attempts_leaves_the_others_theirs(): void
    {
        $ada = $this->makeUser('ada@example.com');
        $spent = $this->signIn($ada);
        $own = $this->signIn($ada);

        foreach (range(1, 30) as $attempt) {
            $this->attempt($spent, '/two-factor-recovery-codes/show')->assertUnprocessable();

            if ($attempt % 10 === 0) {
                $this->travel(61)->seconds();
            }
        }
        $this->attempt($spent, '/two-factor-recovery-codes/show')->assertTooManyRequests();

        Auth::forgetGuards();
        $this->withToken($own)
            ->deleteJson('/sessions/other', ['password' => 'Password-123'])
            ->assertSuccessful();
        $this->assertSame(1, $ada->tokens()->count());
    }

    public function test_an_account_has_a_hundred_attempts_an_hour_over_its_sessions(): void
    {
        $ada = $this->makeUser('ada@example.com');

        foreach (range(1, 10) as $ignored) {
            $token = $this->signIn($ada);

            foreach (range(1, 10) as $attempt) {
                $this->attempt($token, '/two-factor-recovery-codes/show')->assertUnprocessable();
            }
        }

        $this->attempt($this->signIn($ada), '/two-factor-recovery-codes/show')->assertTooManyRequests();
        $this->attempt($this->signIn($this->makeUser('grace@example.com')), '/two-factor-recovery-codes/show')->assertUnprocessable();
    }

    /**
     * One session can mint any number of others through a handoff, so those share what one session has.
     */
    public function test_the_sessions_a_handoff_opened_share_one_budget(): void
    {
        $ada = $this->makeUser('ada@example.com');
        $handedOff = fn (): string => $ada->createToken('device', ['*', HandoffController::TOKEN_ABILITY])->plainTextToken;

        foreach (range(1, 10) as $ignored) {
            $this->attempt($handedOff(), '/two-factor-recovery-codes/show')->assertUnprocessable();
        }

        $this->attempt($handedOff(), '/two-factor-recovery-codes/show')->assertTooManyRequests();
        $this->attempt($this->signIn($ada), '/two-factor-recovery-codes/show')->assertUnprocessable();
    }

    /**
     * An app puts the limiter on a route of its own that checks the password.
     */
    #[TestWith(['host/{provider}/check', 'sanctum', null])]
    #[TestWith(['host/check', 'sanctum', 'app'])]
    #[TestWith(['host/check', 'web', null])]
    public function test_a_route_of_the_app_is_limited_for_every_caller(string $uri, string $guard, ?string $ability): void
    {
        config(['magic-starter.required_ability' => $ability]);
        Routes::post($uri, fn (): Response => response()->noContent())
            ->middleware(["auth:{$guard}", 'throttle:magic-starter-identity-check']);
        $ada = $this->makeUser('ada@example.com');
        $guard === 'web' ? $this->actingAs($ada, 'web') : $this->withToken($ada->createToken('partner', ['read'])->plainTextToken);
        $path = str_replace('{provider}', 'google', $uri);

        foreach (range(1, 10) as $ignored) {
            $this->postJson($path)->assertNoContent();
        }

        $this->postJson($path)->assertTooManyRequests();
    }

    /**
     * Such a token is refused before anything is checked, so it must not spend what the account has.
     */
    public function test_a_token_without_the_required_ability_spends_only_its_own_budget(): void
    {
        $ada = $this->makeUser('ada@example.com');
        config(['magic-starter.required_ability' => 'app']);
        $limits = function (string $token): array {
            Auth::forgetGuards();
            $request = Request::create('/two-factor-recovery-codes/show', 'POST');
            $request->headers->set('Authorization', "Bearer {$token}");
            $this->app->instance('request', $request);

            return Arr::wrap(call_user_func(RateLimiter::limiter('magic-starter-identity-check'), $request));
        };

        $this->assertCount(2, $limits($ada->createToken('partner', ['read'])->plainTextToken));
        $this->assertCount(3, $limits($ada->createToken('phone', ['app'])->plainTextToken));
    }

    public function test_only_a_social_connect_counts_on_the_native_token_route(): void
    {
        $token = $this->signIn($this->makeUser('ada@example.com'));

        foreach (['signin', 'confirm', 'connect'] as $intent) {
            foreach (range(1, 3) as $ignored) {
                $this->withToken($token)
                    ->postJson('/auth/social/google/token', ['intent' => $intent])
                    ->assertUnprocessable();
            }
        }

        // The three connects and this one, of ten a minute.
        $this->attempt($token, '/two-factor-recovery-codes/show')
            ->assertUnprocessable()
            ->assertHeader('X-RateLimit-Remaining', '6');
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

    private function signIn(IdentityCheckLimitTestUser $user): string
    {
        return $user->createToken('device')->plainTextToken;
    }

    /**
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function attempt(string $token, string $path, string $address = '203.0.113.7'): TestResponse
    {
        Auth::forgetGuards();

        return $this->withToken($token)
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
