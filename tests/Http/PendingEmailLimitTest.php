<?php

namespace AnilcanCakir\MagicStarter\Tests\Http;

use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\SanctumServiceProvider;

/**
 * What a change of address and the guesses at its code may cost, with `pending-email` on.
 */
final class PendingEmailLimitTest extends TestCase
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
        $app['config']->set('auth.providers.users.model', PendingEmailLimitTestUser::class);
        $app['config']->set('magic-starter.models.user', PendingEmailLimitTestUser::class);
        // As a published block from before the feature reads: the inline defaults apply.
        $app['config']->set('magic-starter.profile', [
            'contact_changes_per_hour' => 5,
        ]);
        $app['config']->set('magic-starter.features', [
            Features::pendingEmail(),
            Features::emailOtp(),
            Features::extendedProfile(),
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::useUserModel(PendingEmailLimitTestUser::class);
        Notification::fake();

        foreach ([
            'create_users_table',
            'create_personal_access_tokens_table',
            'add_guest_and_phone_fields_to_users_table',
            'add_localization_fields_to_users_table',
            'add_pending_email_to_users_table',
        ] as $migration) {
            (require __DIR__ . "/../../database/migrations/{$migration}.php")->up();
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->string('phone')->nullable();
        });
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();

        parent::tearDown();
    }

    public function test_a_session_has_half_of_what_the_account_has(): void
    {
        $ada = $this->makeUser('ada@example.com');
        $first = $this->signIn($ada);
        $second = $this->signIn($ada);

        foreach (range(1, 3) as $number) {
            $this->change($first, "a{$number}@example.com")->assertOk();
        }
        $this->change($first, 'a4@example.com')->assertTooManyRequests();
        $this->change($second, 'b1@example.com')->assertOk();
        $this->change($second, 'b2@example.com')->assertOk();
        $this->change($second, 'b3@example.com')->assertTooManyRequests();
    }

    public function test_a_network_address_is_limited_over_the_accounts(): void
    {
        foreach (range(1, 30) as $number) {
            $this->change($this->signIn($this->makeUser("u{$number}@example.com")), "n{$number}@example.com")
                ->assertOk();
        }

        $token = $this->signIn($this->makeUser('last@example.com'));
        $this->change($token, 'n31@example.com')->assertTooManyRequests();
        $this->change($token, 'n31@example.com', '198.51.100.1')->assertOk();
    }

    public function test_a_receiving_address_is_limited_over_the_accounts_whether_used_or_free(): void
    {
        config(['magic-starter.profile.email_changes_per_address_per_day' => 2]);
        $this->makeUser('used@example.com');

        foreach (['used', 'free'] as $name) {
            foreach (range(1, 2) as $number) {
                $this->change($this->signIn($this->makeUser("{$name}{$number}@example.com")), "{$name}@example.com")
                    ->assertOk()
                    ->assertHeader('X-RateLimit-Limit', 2)
                    ->assertHeader('X-RateLimit-Remaining', 2 - $number);
            }

            $token = $this->signIn($this->makeUser("{$name}3@example.com"));
            $this->change($token, strtoupper($name) . '@example.com')->assertTooManyRequests();
            $this->change($token, "{$name}-other@example.com")->assertOk();
        }
    }

    public function test_the_default_of_a_receiving_address_is_ten_a_day(): void
    {
        $limits = $this->limits('magic-starter-contact-change', ['email' => 'new@example.com']);

        $this->assertSame(
            [[3, 3600], [30, 3600], [5, 3600], [10, 86400]],
            array_map(fn ($limit): array => [$limit->maxAttempts, $limit->decaySeconds], $limits),
        );
        $this->assertCount(4, array_unique(array_column($limits, 'key')));
        // Neither a phone nor an emptied address sends a mail.
        $this->assertCount(3, $this->limits('magic-starter-contact-change', ['phone' => '+14155552671']));
        $this->assertCount(3, $this->limits('magic-starter-contact-change', ['email' => null]));
        $this->assertCount(3, $this->limits('magic-starter-contact-change', ['email' => ['x']]));
    }

    public function test_the_guesses_at_a_password_are_limited_and_a_name_save_never_is(): void
    {
        config(['magic-starter.profile.contact_changes_per_hour' => 100]);
        $token = $this->signIn($this->makeUser('ada@example.com'));

        foreach (range(1, 10) as $ignored) {
            $this->change($token, 'new@example.com', password: 'Wrong-123')->assertUnprocessable();
        }
        $this->change($token, 'new@example.com')->assertTooManyRequests();

        foreach (range(1, 40) as $number) {
            $this->send($token, 'PUT', '/user/profile', ['name' => "Ada {$number}", 'email' => 'ada@example.com'])
                ->assertOk()
                ->assertHeaderMissing('X-RateLimit-Limit');
        }
    }

    public function test_the_guesses_at_a_code_are_limited_per_session_and_account(): void
    {
        $ada = $this->makeUser('ada@example.com');
        $token = $this->signIn($ada);
        $guess = fn (string $token): TestResponse => $this
            ->send($token, 'POST', '/user/pending-email/confirm', ['code' => '123456']);

        foreach (range(1, 10) as $ignored) {
            $guess($token)->assertUnprocessable();
        }
        $guess($token)->assertTooManyRequests();
        $guess($this->signIn($ada))->assertUnprocessable();

        $this->assertSame(
            [[10, 60], [30, 3600], [60, 3600]],
            array_map(
                fn ($limit): array => [$limit->maxAttempts, $limit->decaySeconds],
                $this->limits('magic-starter-pending-email', []),
            ),
        );
    }

    public function test_the_feature_off_leaves_one_limit_per_account(): void
    {
        config(['magic-starter.features' => [Features::extendedProfile()]]);
        $ada = $this->makeUser('ada@example.com');
        $limits = $this->limits('magic-starter-contact-change', ['email' => 'new@example.com'], $ada);

        $this->assertCount(1, $limits);
        $this->assertSame(5, $limits[0]->maxAttempts);
        $this->assertSame(PendingEmailLimitTestUser::class . '|' . $ada->getKey(), $limits[0]->key);

        $token = $this->signIn($ada);
        foreach (range(1, 12) as $number) {
            $this->send($token, 'PUT', '/user/profile', ['email' => 'ada@example.com', 'name' => "Ada {$number}"])
                ->assertOk()
                ->assertHeaderMissing('X-RateLimit-Limit');
        }
    }

    private function makeUser(string $email): PendingEmailLimitTestUser
    {
        static $password = null;
        $password ??= Hash::make('Password-123');

        return PendingEmailLimitTestUser::query()->forceCreate([
            'name' => 'Ada',
            'email' => $email,
            'password' => $password,
        ]);
    }

    private function signIn(PendingEmailLimitTestUser $user): string
    {
        return $user->createToken('device')->plainTextToken;
    }

    private function change(
        string $token,
        string $email,
        string $address = '203.0.113.7',
        string $password = 'Password-123',
    ): TestResponse {
        return $this->send($token, 'PUT', '/user/profile', ['email' => $email, 'password' => $password], $address);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function send(
        string $token,
        string $method,
        string $uri,
        array $input,
        string $address = '203.0.113.7',
    ): TestResponse {
        Auth::forgetGuards();

        return $this->withServerVariables(['REMOTE_ADDR' => $address])
            ->withToken($token)
            ->json($method, $uri, $input);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<int, \Illuminate\Cache\RateLimiting\Limit>
     */
    private function limits(string $limiter, array $input, ?PendingEmailLimitTestUser $user = null): array
    {
        $user ??= PendingEmailLimitTestUser::query()->first() ?? $this->makeUser('limits@example.com');
        $request = Request::create('/user/profile', 'PUT', $input);
        $request->setUserResolver(fn (): Authenticatable => $user);

        return Arr::wrap(call_user_func(RateLimiter::limiter($limiter), $request));
    }
}

final class PendingEmailLimitTestUser extends Authenticatable
{
    use ConditionallyUsesUuids;
    use HasApiTokens;

    protected $table = 'users';

    protected $guarded = [];
}
