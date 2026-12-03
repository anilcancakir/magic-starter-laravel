<?php

namespace AnilcanCakir\MagicStarter\Tests\Http\Controllers;

use AnilcanCakir\MagicStarter\Http\Controllers\Concerns\AuthenticatesUsers;
use AnilcanCakir\MagicStarter\Http\Resources\SessionResource;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Models\PersonalAccessToken;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\Sanctum;

/**
 * The optional name, abilities and lifetime `createAuthToken()` takes for a token that is not a plain sign-in (the
 * device-code mint), and the proof that a caller passing none of them still gets today's token.
 */
final class CreateAuthTokenOptionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        MagicStarter::reset();

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->timestamps();
        });

        (require __DIR__ . '/../../../database/migrations/create_personal_access_tokens_table.php')->up();

        // Second precision, the precision the `expires_at` column stores.
        $this->freezeSecond();
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();
        parent::tearDown();
    }

    public function test_a_token_with_no_new_arguments_keeps_the_sign_in_name_and_every_ability(): void
    {
        $token = $this->issue(fn ($controller, $user, $request) => $controller->signInMint($user, $request, true, true));

        $this->assertSame('auth_token', $token->name);
        $this->assertSame(['*'], $token->abilities);
        $this->assertNull($token->expires_at);
        $this->assertSame('198.51.100.4', $token->ip_address);
        $this->assertSame('Watchools/1.0 (tvOS 18.0)', $token->user_agent);
    }

    public function test_a_token_with_no_new_arguments_keeps_the_configured_lifetime(): void
    {
        config([
            'magic-starter.token_expiration_minutes' => 30,
            'magic-starter.remember_me_expiration_minutes' => 43200,
        ]);

        $remembered = $this->issue(fn ($controller, $user, $request) => $controller->signInMint(
            $user,
            $request,
            true,
            true,
        ));
        $plain = $this->issue(fn ($controller, $user, $request) => $controller->signInMint(
            $user,
            $request,
            true,
            false,
        ));

        $this->assertTrue($remembered->expires_at->equalTo(now()->addMinutes(43200)));
        $this->assertTrue($plain->expires_at->equalTo(now()->addMinutes(30)));
    }

    public function test_a_named_token_carries_its_name_abilities_and_own_lifetime(): void
    {
        config([
            'magic-starter.token_expiration_minutes' => 30,
            'magic-starter.remember_me_expiration_minutes' => 43200,
        ]);

        $token = $this->issue(fn ($controller, $user, $request) => $controller->mint(
            $user,
            $request,
            true,
            true,
            name: 'Apple TV (tvOS)',
            abilities: ['app'],
            minutes: 60,
        ));

        $this->assertSame('Apple TV (tvOS)', $token->name);
        $this->assertSame(['app'], $token->abilities);
        $this->assertTrue($token->expires_at->equalTo(now()->addMinutes(60)));
        $this->assertSame('198.51.100.4', $token->ip_address);
        $this->assertSame('Watchools/1.0 (tvOS 18.0)', $token->user_agent);
        $this->assertTrue($token->can('app'));
        $this->assertFalse($token->can('*'));
    }

    public function test_own_minutes_set_an_expiry_when_the_configured_lifetime_is_none(): void
    {
        $token = $this->issue(fn ($controller, $user, $request) => $controller->lifetimeMint($user, $request, 129600));

        $this->assertSame('auth_token', $token->name);
        $this->assertSame(['*'], $token->abilities);
        $this->assertTrue($token->expires_at->equalTo(now()->addMinutes(129600)));
    }

    public function test_the_session_list_names_each_token(): void
    {
        $token = $this->issue(fn ($controller, $user, $request) => $controller->mint(
            $user,
            $request,
            true,
            false,
            name: 'Apple TV (tvOS)',
            abilities: ['app'],
            minutes: 60,
        ));

        $request = Request::create('/sessions');
        $request->setUserResolver(fn () => $token->tokenable->withAccessToken($token));

        $data = (new SessionResource($token))->toArray($request);

        $this->assertSame('Apple TV (tvOS)', $data['name']);
        $this->assertTrue($data['is_current_device']);
    }

    /**
     * Mint through the trait for a fresh user and read the stored token back.
     *
     * @param  callable(CreateAuthTokenOptionsTestController, CreateAuthTokenOptionsTestUser, Request): string  $mint
     */
    private function issue(callable $mint): PersonalAccessToken
    {
        $user = CreateAuthTokenOptionsTestUser::query()->create([
            'name' => 'Jane',
        ]);
        $request = Request::create('/auth/device/token', 'POST', server: [
            'REMOTE_ADDR' => '198.51.100.4',
            'HTTP_USER_AGENT' => 'Watchools/1.0 (tvOS 18.0)',
        ]);

        $plainText = $mint(new CreateAuthTokenOptionsTestController, $user, $request);
        $token = Sanctum::personalAccessTokenModel()::findToken($plainText);

        $this->assertInstanceOf(PersonalAccessToken::class, $token);

        return $token;
    }
}

/**
 * A controller that exposes the trait's mint, the way every sign-in controller reaches it.
 */
final class CreateAuthTokenOptionsTestController
{
    use AuthenticatesUsers;

    /**
     * The call every existing sign-in path makes, with none of the new arguments.
     */
    public function signInMint(mixed $user, Request $request, bool $storeDeviceInfo, bool $remember): string
    {
        return $this->createAuthToken($user, $request, $storeDeviceInfo, $remember);
    }

    public function lifetimeMint(mixed $user, Request $request, int $minutes): string
    {
        return $this->createAuthToken($user, $request, minutes: $minutes);
    }

    /**
     * @param  list<string>  $abilities
     */
    public function mint(
        mixed $user,
        Request $request,
        bool $storeDeviceInfo,
        bool $remember,
        string $name,
        array $abilities,
        int $minutes,
    ): string {
        return $this->createAuthToken(
            $user,
            $request,
            $storeDeviceInfo,
            $remember,
            name: $name,
            abilities: $abilities,
            minutes: $minutes,
        );
    }
}

final class CreateAuthTokenOptionsTestUser extends User
{
    use ConditionallyUsesUuids;
    use HasApiTokens;

    protected $table = 'users';

    protected $guarded = [];
}
