<?php

namespace AnilcanCakir\MagicStarter\Tests\Traits;

use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Http\Middleware\RequireVerifiedEmail;
use AnilcanCakir\MagicStarter\Http\Resources\UserResource;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Models\SocialAccount;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteUser;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use AnilcanCakir\MagicStarter\Traits\MustVerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail as MustVerifyEmailContract;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\SanctumServiceProvider;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Who has to prove an address before an app lets them on, as the user resource and the middleware answer it.
 */
final class RequiresEmailVerificationTest extends TestCase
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

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::reset();
        config([
            'magic-starter.models.user' => EmailGateUser::class,
            'magic-starter.features' => [
                Features::emailVerification(),
                Features::socialLogin(),
            ],
        ]);

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->string('phone')->nullable();
            $table->boolean('is_guest')->default(false);
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamps();
        });

        foreach (['create_social_accounts_table', 'create_personal_access_tokens_table'] as $migration) {
            (require __DIR__ . '/../../database/migrations/' . $migration . '.php')->up();
        }
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    #[DataProvider('accounts')]
    public function test_the_user_resource_says_whether_the_address_has_to_be_proven(
        array $attributes,
        bool $expected,
    ): void {
        $this->assertSame($expected, $this->answer($this->account($attributes)));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function accounts(): iterable
    {
        yield 'an address nobody proved' => [[], true];
        yield 'a proven address, by the link or a mailed code' => [['email_verified_at' => '2026-01-01 00:00:00'], false];
        yield 'no address' => [['email' => null, 'phone' => '+15551234567'], false];
        yield 'an empty address' => [['email' => ''], false];
        yield 'a guest with an address' => [['is_guest' => true], false];
        // A code sent to a phone leaves no mark, and a number can be typed into the profile.
        yield 'a phone nobody can vouch for' => [['phone' => '+15551234567'], true];
    }

    public function test_nobody_has_to_while_the_feature_is_off(): void
    {
        config(['magic-starter.features' => [Features::socialLogin()]]);

        $this->assertFalse($this->answer($this->account()));
    }

    /**
     * A link is confirmed only while the address of that moment is proven, so beside an unproven one it says
     * that the address changed since. Nobody has proven the new one.
     */
    public function test_a_confirmed_provider_link_does_not_prove_a_changed_address(): void
    {
        $user = $this->account();
        SocialAccount::query()->create([
            'user_id' => $user->getKey(),
            'provider' => 'google',
            'provider_user_id' => 'sub-1',
            'email_at_link' => 'before@example.com',
            'owner_confirmed' => true,
        ]);

        $this->assertTrue($this->answer($user));
    }

    public function test_it_asks_the_database_nothing(): void
    {
        $user = $this->account();

        DB::enableQueryLog();

        $this->assertTrue($user->requiresEmailVerification());
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_a_model_that_overrides_the_method_decides(): void
    {
        $user = $this->account(model: EmailGateOverridingUser::class);

        $this->assertFalse($this->answer($user));
        $this->gatedRoute();
        $this->actingAs($user)->getJson('/gated')->assertOk();
    }

    public function test_a_model_that_does_not_verify_addresses_is_never_asked_to(): void
    {
        $user = $this->account(model: ConcreteUser::class);

        $this->assertFalse($this->answer($user));
        $this->gatedRoute();
        $this->actingAs($user)->getJson('/gated')->assertOk();
    }

    public function test_the_middleware_refuses_with_a_code_until_the_address_is_proven(): void
    {
        $this->gatedRoute();
        $user = $this->account();

        // No Accept header: the client gets the same body, never a redirect.
        $this->actingAs($user)->get('/gated')->assertForbidden()->assertExactJson([
            'message' => 'Confirm your email address to continue.',
            'code' => 'email_unverified',
        ]);

        $user->markEmailAsVerified();

        $this->actingAs($user)->get('/gated')->assertOk();
    }

    public function test_the_middleware_leaves_a_request_with_no_caller_to_the_auth_middleware(): void
    {
        $this->gatedRoute();

        $this->getJson('/gated')->assertOk();
    }

    /**
     * An app's own group may name the gate first; without the priority it would see no caller yet and let it in.
     */
    public function test_the_middleware_runs_after_the_authentication_wherever_it_is_listed(): void
    {
        Route::middlewareGroup('gate-first', [RequireVerifiedEmail::class]);
        Route::get('/gated', static fn (): string => 'in')->middleware(['gate-first', 'auth:sanctum']);
        $held = $this->account(['email' => 'held@example.com']);
        $proven = $this->account(['email' => 'proven@example.com', 'email_verified_at' => now()]);

        $this->withToken($held->createToken('test')->plainTextToken)
            ->getJson('/gated')
            ->assertForbidden()
            ->assertJsonPath('code', 'email_unverified');

        Auth::forgetGuards();
        $this->withToken($proven->createToken('test')->plainTextToken)->getJson('/gated')->assertOk();

        Auth::forgetGuards();
        $this->withToken('1|unknown')->getJson('/gated')->assertUnauthorized();
    }

    protected function withSecondFactor($app): void
    {
        $app['config']->set('magic-starter.features', [
            Features::emailVerification(),
            Features::twoFactorAuthentication(),
        ]);
    }

    #[DefineEnvironment('withSecondFactor')]
    #[TestWith(['/two-factor-authentication'])]
    #[TestWith(['/two-factor-authentication/confirm'])]
    public function test_a_second_factor_is_set_up_only_beside_a_proven_address(string $endpoint): void
    {
        $held = $this->account(['email' => 'held@example.com']);
        $proven = $this->account(['email' => 'proven@example.com', 'email_verified_at' => now()]);

        $this->withToken($held->createToken('test')->plainTextToken)
            ->postJson($endpoint)
            ->assertForbidden()
            ->assertJsonPath('code', 'email_unverified');

        // Turning one off stays open to every account that has it.
        Auth::forgetGuards();
        $this->withToken($held->createToken('test')->plainTextToken)
            ->deleteJson('/two-factor-authentication')
            ->assertUnprocessable();

        Auth::forgetGuards();
        $this->withToken($proven->createToken('test')->plainTextToken)->postJson($endpoint)->assertUnprocessable();
    }

    private function gatedRoute(): void
    {
        Route::get('/gated', static fn (): string => 'in')->middleware(RequireVerifiedEmail::class);
    }

    private function answer(ConcreteUser $user): bool
    {
        return (new UserResource($user))->resolve(Request::create('/'))['requires_email_verification'];
    }

    /**
     * @template TUser of ConcreteUser
     *
     * @param  array<string, mixed>  $attributes
     * @param  class-string<TUser>  $model
     * @return TUser
     */
    private function account(array $attributes = [], string $model = EmailGateUser::class): ConcreteUser
    {
        return $model::query()->forceCreate([
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
            ...$attributes,
        ]);
    }
}

class EmailGateUser extends ConcreteUser implements MustVerifyEmailContract
{
    use HasApiTokens;
    use MustVerifyEmail;
}

final class EmailGateOverridingUser extends EmailGateUser
{
    public function requiresEmailVerification(): bool
    {
        return false;
    }
}
