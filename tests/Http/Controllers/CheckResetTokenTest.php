<?php

namespace AnilcanCakir\MagicStarter\Tests\Http\Controllers;

use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Tests\Fixtures\CountingHasher;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Passwords\PasswordBrokerManager;
use Illuminate\Auth\Passwords\TokenRepositoryInterface;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * `POST auth/reset-password/check` and `POST auth/reset-password` through the
 * package's own routes: a live token passes the check and survives it, and
 * everything else is one answer on both that costs one hash check, whether or
 * not the address has an account.
 */
final class CheckResetTokenTest extends TestCase
{
    private const EMAIL = 'ada@example.com';

    private const PASSWORD = 'New-Password-123';

    private const CHECK = '/auth/reset-password/check';

    private const RESET = '/auth/reset-password';

    private CountingHasher $hasher;

    private int $address = 0;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $app['config']->set('auth.providers.users.model', CheckResetTokenTestUser::class);
        $app['config']->set('magic-starter.models.user', CheckResetTokenTestUser::class);
        $app['config']->set('magic-starter.features', []);
    }

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::useUserModel(CheckResetTokenTestUser::class);

        // Refusals are padded to a minimum time, which no test has to wait for.
        Sleep::fake();

        $this->hasher = CountingHasher::install($this->app);

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique()->nullable();
            $table->string('password')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('password_reset_tokens', function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();

        parent::tearDown();
    }

    #[DataProvider('drivers')]
    public function test_a_live_token_passes_and_still_resets_the_password(string $driver): void
    {
        config(['auth.passwords.users.driver' => $driver]);
        $token = Password::createToken($this->makeUser(self::EMAIL));

        $this->check($token, 'Ada@Example.com')->assertNoContent();
        $this->check($token, self::EMAIL)->assertNoContent();

        $this->reset($token)
            ->assertOk()
            ->assertExactJson(['data' => null, 'message' => __(Password::PASSWORD_RESET)]);

        $this->assertTrue(Hash::check(self::PASSWORD, CheckResetTokenTestUser::query()->sole()->password));
    }

    public function test_the_mailed_link_of_a_sub_address_passes_the_check(): void
    {
        $user = $this->makeUser('ada+work@example.com');
        $mail = (new ResetPassword(Password::createToken($user)))->toMail($user);
        $link = Request::create((string) $mail->actionUrl);

        $this->check($link->query('token'), $link->query('email'))->assertNoContent();
    }

    #[DataProvider('routesAndDrivers')]
    public function test_every_refusal_is_the_same_answer_for_the_same_work(string $route, string $driver): void
    {
        config(['auth.passwords.users.driver' => $driver]);
        $token = str_repeat('a', 64);

        // Expired.
        $expired = Password::createToken($this->makeUser('expired@example.com'));
        $this->travel(61)->minutes();

        // Used.
        $used = Password::createToken($this->makeUser(self::EMAIL));
        $this->reset($used)->assertOk();

        // Replaced.
        $replacing = $this->makeUser('replaced@example.com');
        $replaced = Password::createToken($replacing);
        Password::createToken($replacing);

        // Another address's live token, and an account that never asked for one.
        $foreign = Password::createToken($this->makeUser('other@example.com'));
        $this->makeUser('quiet@example.com');

        // The first refusal of an installation also makes the stand-in hash.
        $this->send($route, $token, 'warm-up@example.com')->assertUnprocessable();

        $refusals = [
            'unknown address' => [$token, 'nobody@example.com'],
            'no pending token' => [$token, 'quiet@example.com'],
            'wrong token' => [$token, 'replaced@example.com'],
            'expired token' => [$expired, 'expired@example.com'],
            'used token' => [$used, self::EMAIL],
            'replaced token' => [$replaced, 'replaced@example.com'],
            'token of another address' => [$foreign, 'replaced@example.com'],
            'live token, unknown address' => [$foreign, 'nobody@example.com'],
        ];
        $expected = json_encode([
            'data' => null,
            'message' => __(Password::INVALID_TOKEN),
        ]);

        foreach ($refusals as $case => [$sent, $email]) {
            $this->hasher->forget();

            $response = $this->send($route, $sent, $email)->assertUnprocessable();

            $this->assertSame($expected, $response->getContent(), $case);
            $this->assertSame([1, 0], [$this->hasher->checks, $this->hasher->makes], $case);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function drivers(): array
    {
        return [
            'database tokens' => ['database'],
            'cache tokens' => ['cache'],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function routesAndDrivers(): array
    {
        return [
            'check, database tokens' => [self::CHECK, 'database'],
            'check, cache tokens' => [self::CHECK, 'cache'],
            'reset, database tokens' => [self::RESET, 'database'],
            'reset, cache tokens' => [self::RESET, 'cache'],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function routes(): array
    {
        return [
            'check' => [self::CHECK],
            'reset' => [self::RESET],
        ];
    }

    #[DataProvider('routes')]
    public function test_every_refusal_takes_the_minimum_time_of_the_broker(string $route): void
    {
        // Longer than any hash check, so each refusal has a remainder to wait.
        config(['auth.timebox_duration' => 60_000_000]);
        Password::createToken($this->makeUser(self::EMAIL));

        $this->send($route, 'wrong', self::EMAIL)->assertUnprocessable();
        $this->send($route, 'wrong', 'nobody@example.com')->assertUnprocessable();

        Sleep::assertSleptTimes(2);
    }

    #[DataProvider('routes')]
    public function test_a_token_that_is_not_a_string_is_one_answer_for_every_address(string $route): void
    {
        Password::createToken($this->makeUser(self::EMAIL));
        $this->hasher->forget();

        $known = $this->send($route, ['a'], self::EMAIL)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['token']);
        $unknown = $this->send($route, ['a'], 'nobody@example.com')->assertUnprocessable();

        $this->assertSame($known->getContent(), $unknown->getContent());
        $this->assertSame(0, $this->hasher->checks);
    }

    /**
     * A link that was live while the host changed its hashing driver.
     */
    #[DataProvider('routesAndDrivers')]
    public function test_a_stored_token_of_another_algorithm_is_refused_like_any_other(string $route, string $driver): void
    {
        config(['auth.passwords.users.driver' => $driver, 'hashing.bcrypt.verify' => true, 'hashing.driver' => 'argon2id']);
        $token = Password::createToken($this->makeUser(self::EMAIL));
        config(['hashing.driver' => 'bcrypt']);
        Exceptions::fake();

        $this->send($route, $token, self::EMAIL)
            ->assertUnprocessable()
            ->assertExactJson(['data' => null, 'message' => __(Password::INVALID_TOKEN)]);

        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_a_token_repository_of_the_host_decides_for_itself(): void
    {
        $this->makeUser(self::EMAIL);
        $this->app->instance('auth.password', new CheckResetTokenTestBrokers($this->app));
        Password::clearResolvedInstance('auth.password');

        $this->check('host-token', self::EMAIL)->assertNoContent();
        $this->check('another-token', self::EMAIL)->assertUnprocessable();
        $this->check('host-token', 'nobody@example.com')->assertUnprocessable();
    }

    public function test_the_stand_in_hash_follows_the_configured_cost(): void
    {
        $this->check('token', 'nobody@example.com')->assertUnprocessable();
        $before = $this->hasher->checkedAgainst;

        config(['hashing.bcrypt.rounds' => 5]);
        $this->hasher->forgetDrivers();
        $this->check('token', 'nobody@example.com')->assertUnprocessable();

        $this->assertNotSame($before, $this->hasher->checkedAgainst);
        $this->assertSame(5, password_get_info($this->hasher->checkedAgainst)['options']['cost']);
    }

    /**
     * The rules run before anything is looked up, so they answer alike too.
     *
     * @param  array<string, mixed>  $input
     */
    #[DataProvider('malformedInput')]
    public function test_a_malformed_request_is_refused_by_the_rules(array $input, string $field): void
    {
        Password::createToken($this->makeUser(self::EMAIL));

        $this->postJson(self::CHECK, $input)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field]);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function malformedInput(): array
    {
        return [
            'no token' => [['email' => self::EMAIL], 'token'],
            'token as an array' => [['email' => self::EMAIL, 'token' => ['a']], 'token'],
            'no email' => [['token' => 'a'], 'email'],
            'not an email' => [['email' => 'ada', 'token' => 'a'], 'email'],
        ];
    }

    public function test_the_check_spends_the_limit_of_the_reset(): void
    {
        $this->freezeSecond();
        $token = Password::createToken($this->makeUser(self::EMAIL));

        foreach (range(1, 3) as $ignored) {
            $this->check('wrong', self::EMAIL, '203.0.113.7')->assertUnprocessable();
        }

        $this->check($token, self::EMAIL, '203.0.113.7')->assertTooManyRequests();
        $this->reset($token, '203.0.113.7')->assertTooManyRequests();
    }

    private function makeUser(string $email): CheckResetTokenTestUser
    {
        return CheckResetTokenTestUser::query()->forceCreate([
            'name' => 'Ada',
            'email' => $email,
            'password' => 'unused',
        ]);
    }

    /**
     * Each call comes from an address of its own unless one is named, so the limiter stays out of the way.
     *
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function check(string $token, string $email, ?string $address = null): TestResponse
    {
        return $this->send(self::CHECK, $token, $email, $address);
    }

    /**
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function reset(string $token, ?string $address = null): TestResponse
    {
        return $this->send(self::RESET, $token, self::EMAIL, $address);
    }

    /**
     * The new password goes to both routes, and the check ignores it.
     *
     * @param  string|array<int, string>  $token
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function send(string $route, string|array $token, string $email, ?string $address = null): TestResponse
    {
        return $this->fromAddress($address)->postJson($route, [
            'token' => $token,
            'email' => $email,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ]);
    }

    private function fromAddress(?string $address): self
    {
        return $this->withServerVariables([
            'REMOTE_ADDR' => $address ?? '198.51.100.' . ++$this->address,
        ]);
    }
}

/**
 * The password brokers of a host that keeps its tokens in its own way.
 */
final class CheckResetTokenTestBrokers extends PasswordBrokerManager
{
    protected function createTokenRepository(array $config): TokenRepositoryInterface
    {
        return new class implements TokenRepositoryInterface
        {
            public function create(CanResetPassword $user): string
            {
                return 'host-token';
            }

            public function exists(CanResetPassword $user, #[\SensitiveParameter] $token): bool
            {
                return $token === 'host-token';
            }

            public function recentlyCreatedToken(CanResetPassword $user): bool
            {
                return false;
            }

            public function delete(CanResetPassword $user): void {}

            public function deleteExpired(): void {}
        };
    }
}

final class CheckResetTokenTestUser extends Authenticatable
{
    use HasUuids;

    protected $table = 'users';
}
