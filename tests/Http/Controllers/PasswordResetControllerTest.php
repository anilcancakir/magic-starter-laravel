<?php

namespace AnilcanCakir\MagicStarter\Tests\Http\Controllers;

use AnilcanCakir\MagicStarter\Http\Controllers\PasswordResetController;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Mockery;

class PasswordResetControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::reset();

        config([
            'magic-starter.models.user' => PasswordResetTestUser::class,
            'magic-starter.models.team' => PasswordResetControllerTestTeam::class,
        ]);

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('password')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Route::post('/forgot-password', [PasswordResetController::class, 'sendResetLinkEmail']);
        Route::post('/reset-password', [PasswordResetController::class, 'reset']);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        MagicStarter::reset();
        parent::tearDown();
    }

    public function test_send_reset_link_email_always_returns_ok_to_prevent_enumeration(): void
    {
        Password::shouldReceive('sendResetLink')
            ->once()
            ->with(['email' => 'john@example.com'])
            ->andReturn(Password::RESET_LINK_SENT);

        $response = $this->postJson('/forgot-password', [
            'email' => 'john@example.com',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('message', 'If an account with that email exists, a password reset link has been sent.');
    }

    public function test_send_reset_link_email_returns_ok_even_when_user_not_found(): void
    {
        Password::shouldReceive('sendResetLink')
            ->once()
            ->with(['email' => 'missing@example.com'])
            ->andReturn(Password::INVALID_USER);

        $response = $this->postJson('/forgot-password', [
            'email' => 'missing@example.com',
        ]);

        // Always returns 200 to prevent email enumeration.
        $response
            ->assertOk()
            ->assertJsonPath('message', 'If an account with that email exists, a password reset link has been sent.');
    }

    public function test_reset_returns_ok_when_password_is_reset(): void
    {
        $user = new PasswordResetTestUser;
        $user->password = Hash::make('Old-Password-123');
        $user->save();

        Password::shouldReceive('reset')
            ->once()
            ->andReturnUsing(function (array $credentials, callable $callback) use ($user): string {
                $callback($user, $credentials['password']);

                return Password::PASSWORD_RESET;
            });

        $response = $this->postJson('/reset-password', [
            'token' => 'token-1',
            'email' => 'john@example.com',
            'password' => 'New-Password-123',
            'password_confirmation' => 'New-Password-123',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('message', __((string) Password::PASSWORD_RESET));

        $this->assertTrue(Hash::check('New-Password-123', $user->password));
        $this->assertNotNull($user->remember_token);
        $this->assertFalse($user->isDirty());
        $this->assertSame($user->password, $user->fresh()?->password);
    }

    public function test_reset_returns_bad_request_when_broker_fails(): void
    {
        Password::shouldReceive('reset')
            ->once()
            ->andReturn(Password::INVALID_TOKEN);

        $response = $this->postJson('/reset-password', [
            'token' => 'invalid-token',
            'email' => 'john@example.com',
            'password' => 'New-Password-123',
            'password_confirmation' => 'New-Password-123',
        ]);

        $response
            ->assertStatus(422)
            ->assertJsonPath('message', __((string) Password::INVALID_TOKEN));
    }
}

/**
 * A user without Sanctum's `HasApiTokens`.
 *
 * @property string|null $password
 * @property string|null $remember_token
 */
final class PasswordResetTestUser extends User
{
    protected $table = 'users';
}

final class PasswordResetControllerTestTeam {}
