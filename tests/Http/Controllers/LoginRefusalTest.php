<?php

namespace AnilcanCakir\MagicStarter\Tests\Http\Controllers;

use AnilcanCakir\MagicStarter\Http\Controllers\AuthController;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Tests\Fixtures\CountingHasher;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

/**
 * `POST auth/login` through the package's own route: every refused sign-in is
 * one answer that costs one hash check, whichever identifier it names.
 */
final class LoginRefusalTest extends TestCase
{
    private const PASSWORD = 'Right-Password-123';

    private CountingHasher $hasher;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $app['config']->set('auth.providers.users.model', LoginRefusalTestUser::class);
        $app['config']->set('magic-starter.models.user', LoginRefusalTestUser::class);
        $app['config']->set('magic-starter.features', []);
        $app['config']->set('magic-starter.auth.email', true);
        $app['config']->set('magic-starter.auth.phone', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        ini_set('zend.exception_ignore_args', '0');
        MagicStarter::useUserModel(LoginRefusalTestUser::class);

        $this->hasher = CountingHasher::install($this->app);

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique()->nullable();
            $table->string('phone')->unique()->nullable();
            $table->string('password')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();

        parent::tearDown();
    }

    #[DataProvider('identifiers')]
    public function test_every_refusal_is_the_same_answer_for_the_same_work(
        string $field,
        string $unknown,
        string $withPassword,
        string $withoutPassword,
        string $withEmptyPassword,
    ): void {
        $this->makeUser($field, $withPassword, Hash::make(self::PASSWORD));
        $this->makeUser($field, $withoutPassword, null);
        $this->makeUser($field, $withEmptyPassword, '');

        // The first refusal of an installation also makes the stand-in hash.
        $this->login($field, $unknown, 'warm-up')->assertUnauthorized();

        $refusals = [
            'unknown identifier' => $unknown,
            'wrong password' => $withPassword,
            'account without a password' => $withoutPassword,
            'account with an empty password' => $withEmptyPassword,
        ];
        $expected = json_encode([
            'message' => __('magic-starter::auth.invalid_credentials'),
        ]);

        foreach ($refusals as $case => $identifier) {
            $this->hasher->forget();

            $response = $this->login($field, $identifier, 'Wrong-Password-123')->assertUnauthorized();

            $this->assertSame($expected, $response->getContent(), $case);
            $this->assertSame([1, 0], [$this->hasher->checks, $this->hasher->makes], $case);
        }
    }

    /**
     * An imported account can carry a hash the configured hasher refuses to read.
     */
    #[TestWith(['!'])]
    #[TestWith(['$argon2id$v=19$m=65536,t=4,p=1$c29tZXNhbHRzb21lc2FsdA$RdescudvJCsgt3ub+b7dWRWJTmaaJObGcgLnIYhH+mQ'])]
    public function test_a_stored_value_of_another_algorithm_is_refused_like_any_other_and_reported(string $stored): void
    {
        config(['hashing.bcrypt.verify' => true]);
        Exceptions::fake();
        $this->makeUser('email', 'imported@example.com', $stored);
        $this->login('email', 'nobody@example.com', 'warm-up')->assertUnauthorized();
        $this->hasher->forget();

        $this->login('email', 'imported@example.com', 'Wrong-Password-123')
            ->assertUnauthorized()
            ->assertExactJson(['message' => __('magic-starter::auth.invalid_credentials')]);

        Exceptions::assertReported(RuntimeException::class);
        $this->assertNoSecretInReports([
            'Wrong-Password-123',
            $stored,
        ]);
        $this->assertSame(
            ['$2y$', 0],
            [substr($this->hasher->checkedAgainst, 0, 4), $this->hasher->makes],
            'A readable hash was checked in its place.',
        );
    }

    public function test_a_password_the_hasher_refuses_to_renew_still_signs_in(): void
    {
        config(['hashing.bcrypt.rounds' => 5, 'hashing.bcrypt.limit' => 10]);
        $this->hasher->forgetDrivers();
        Exceptions::fake();
        $this->makeUser('email', 'ada@example.com', password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));

        $this->login('email', 'ada@example.com', self::PASSWORD)->assertOk();

        $this->assertStringStartsWith('$2y$04$', $this->storedPassword('ada@example.com'));
        Exceptions::assertReported(RuntimeException::class);
        $this->assertNoSecretInReports([self::PASSWORD]);
    }

    public function test_a_hash_of_an_older_cost_is_renewed_by_a_sign_in(): void
    {
        config(['hashing.bcrypt.rounds' => 5]);
        $this->hasher->forgetDrivers();
        $this->makeUser('email', 'ada@example.com', password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));

        $this->login('email', 'ada@example.com', 'Wrong-Password-123')->assertUnauthorized();
        $this->assertStringStartsWith('$2y$04$', $this->storedPassword('ada@example.com'));

        $this->login('email', 'ada@example.com', self::PASSWORD)->assertOk();
        $this->assertStringStartsWith('$2y$05$', $this->storedPassword('ada@example.com'));
        $this->login('email', 'ada@example.com', self::PASSWORD)->assertOk();
    }

    public function test_a_host_can_keep_the_older_hash(): void
    {
        config(['hashing.bcrypt.rounds' => 5, 'hashing.rehash_on_login' => false]);
        $this->hasher->forgetDrivers();
        $this->makeUser('email', 'ada@example.com', password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));

        $this->login('email', 'ada@example.com', self::PASSWORD)->assertOk();

        $this->assertStringStartsWith('$2y$04$', $this->storedPassword('ada@example.com'));
    }

    public function test_an_empty_email_beside_the_phone_leaves_the_phone_to_sign_in(): void
    {
        $this->makeUser('phone', '+905551110003', Hash::make(self::PASSWORD));

        $this->withoutMiddleware(ConvertEmptyStringsToNull::class)->postJson('/auth/login', [
            'email' => '',
            'phone' => '+905551110003',
            'password' => self::PASSWORD,
        ])->assertOk();
    }

    public function test_the_email_is_counted_where_neither_identity_is_configured(): void
    {
        config(['magic-starter.auth.email' => false, 'magic-starter.auth.phone' => false]);

        foreach (range(1, 6) as $attempt) {
            $this->login('email', "any{$attempt}@example.com", 'Wrong-Password-123')->assertUnauthorized();
        }
    }

    #[DataProvider('identifiers')]
    public function test_the_right_password_signs_in_for_one_hash_check(
        string $field,
        string $unknown,
        string $withPassword,
    ): void {
        $this->makeUser($field, $withPassword, Hash::make(self::PASSWORD));
        $this->hasher->forget();

        $this->login($field, $withPassword, self::PASSWORD)
            ->assertOk()
            ->assertJsonPath('data.user.' . $field, $withPassword);

        $this->assertSame([1, 0], [$this->hasher->checks, $this->hasher->makes]);
    }

    public function test_an_email_beside_the_phone_is_not_read_where_the_phone_alone_signs_in(): void
    {
        config(['magic-starter.auth.email' => false]);
        $this->makeUser('phone', '+905551110002', Hash::make('Other-Password-123'));
        $this->makeUser('phone', '+905551110003', Hash::make(self::PASSWORD));

        $this->postJson('/auth/login', [
            'email' => 'any@example.com',
            'phone' => '+905551110003',
            'password' => 'Other-Password-123',
        ])->assertUnauthorized();
        $this->postJson('/auth/login', [
            'email' => 'any@example.com',
            'phone' => '+905551110003',
            'password' => self::PASSWORD,
        ])->assertOk()->assertJsonPath('data.user.phone', '+905551110003');
    }

    public function test_an_email_beside_the_phone_opens_no_attempts_of_its_own(): void
    {
        config(['magic-starter.auth.email' => false]);

        foreach (range(1, 6) as $attempt) {
            $response = $this->postJson('/auth/login', [
                'email' => "any{$attempt}@example.com",
                'phone' => '+905551110002',
                'password' => 'Wrong-Password-123',
            ]);
        }

        $response->assertTooManyRequests();
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string}>
     */
    public static function identifiers(): array
    {
        return [
            'email' => ['email', 'nobody@example.com', 'ada@example.com', 'social@example.com', 'empty@example.com'],
            'phone' => ['phone', '+905551110001', '+905551110002', '+905551110003', '+905551110004'],
        ];
    }

    private function makeUser(string $field, string $identifier, ?string $password): void
    {
        LoginRefusalTestUser::query()->forceCreate([
            'name' => 'Ada',
            $field => $identifier,
            'password' => $password,
        ]);
    }

    /**
     * An error tracker sends the arguments of every frame, and those of the exceptions behind it.
     *
     * @param  list<string>  $secrets
     */
    private function assertNoSecretInReports(array $secrets): void
    {
        $this->assertSame('0', ini_get('zend.exception_ignore_args'), 'The frames carry their arguments.');

        Exceptions::assertReported(function (RuntimeException $exception) use ($secrets): bool {
            for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
                // The frames up to the controller; those behind it are the ones of this test.
                foreach ($current->getTrace() as $frame) {
                    foreach ($frame['args'] ?? [] as $argument) {
                        $this->assertSame([], array_intersect($secrets, array_filter(Arr::flatten([$argument]), 'is_string')));
                    }

                    if (($frame['class'] ?? '') === AuthController::class && $frame['function'] === 'login') {
                        break;
                    }
                }
            }

            return true;
        });
    }

    private function storedPassword(string $email): string
    {
        return (string) LoginRefusalTestUser::query()->where('email', $email)->value('password');
    }

    /**
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function login(string $field, string $identifier, string $password): TestResponse
    {
        return $this->postJson('/auth/login', [
            $field => $identifier,
            'password' => $password,
        ]);
    }
}

final class LoginRefusalTestUser extends Authenticatable
{
    use HasUuids;

    protected $table = 'users';
}
