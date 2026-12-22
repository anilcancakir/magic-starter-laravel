<?php

namespace AnilcanCakir\MagicStarter\Tests\Http\Controllers;

use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Auth\Passwords\PasswordBrokerManager;
use Illuminate\Auth\Passwords\TokenRepositoryInterface;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Hashing\HashManager;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * `POST auth/reset-password/check` through the package's own route: a live
 * token answers 204 and survives, and everything else is one answer that costs
 * one hash check, whether or not the address has an account.
 */
final class CheckResetTokenTest extends TestCase
{
    private const EMAIL = 'ada@example.com';

    private const PASSWORD = 'New-Password-123';

    private CheckResetTokenTestHasher $hasher;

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

        // Before the broker is resolved, because its token repository keeps the hasher.
        $this->hasher = new CheckResetTokenTestHasher($this->app);
        $this->app->instance('hash', $this->hasher);
        Hash::clearResolvedInstance('hash');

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

        $this->reset($token)->assertOk();
    }

    #[DataProvider('drivers')]
    public function test_every_refusal_is_the_same_answer_for_the_same_work(string $driver): void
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
        $this->check($token, 'warm-up@example.com')->assertUnprocessable();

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

            $response = $this->check($sent, $email)->assertUnprocessable();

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

        $this->postJson('/auth/reset-password/check', $input)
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
        return $this->fromAddress($address)->postJson('/auth/reset-password/check', [
            'token' => $token,
            'email' => $email,
        ]);
    }

    /**
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function reset(string $token, ?string $address = null): TestResponse
    {
        return $this->fromAddress($address)->postJson('/auth/reset-password', [
            'token' => $token,
            'email' => self::EMAIL,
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

final class CheckResetTokenTestHasher extends HashManager
{
    public int $checks = 0;

    public int $makes = 0;

    public string $checkedAgainst = '';

    public function make(#[\SensitiveParameter] $value, array $options = [])
    {
        $this->makes++;

        return parent::make($value, $options);
    }

    public function check(#[\SensitiveParameter] $value, $hashedValue, array $options = [])
    {
        $this->checks++;
        $this->checkedAgainst = $hashedValue;

        return parent::check($value, $hashedValue, $options);
    }

    public function forget(): void
    {
        $this->checks = 0;
        $this->makes = 0;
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
