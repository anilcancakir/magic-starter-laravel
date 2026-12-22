<?php

namespace AnilcanCakir\MagicStarter\Tests\Http\Controllers;

use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Tests\Fixtures\CountingHasher;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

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
