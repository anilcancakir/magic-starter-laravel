<?php

namespace AnilcanCakir\MagicStarter\Tests\Traits;

use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Http\Middleware\RequireVerifiedEmail;
use AnilcanCakir\MagicStarter\Http\Resources\UserResource;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Models\SocialAccount;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteUser;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use AnilcanCakir\MagicStarter\Traits\MustVerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail as MustVerifyEmailContract;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Who has to prove an address before an app lets them on, as the user resource and the middleware answer it.
 */
final class RequiresEmailVerificationTest extends TestCase
{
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

        (require __DIR__ . '/../../database/migrations/create_social_accounts_table.php')->up();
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
     * @param  array<string, mixed>  $link
     */
    #[DataProvider('links')]
    public function test_only_a_confirmed_and_unrevoked_link_counts_as_a_proven_way_in(
        array $link,
        bool $expected,
    ): void {
        $user = $this->account();
        $this->link($user, $link);

        $this->assertSame($expected, $this->answer($user));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function links(): iterable
    {
        yield 'confirmed' => [['owner_confirmed' => true], false];
        yield 'the provider did not vouch' => [['owner_confirmed' => false], true];
        yield 'revoked at the provider' => [['owner_confirmed' => true, 'revoked_at' => '2026-01-01 00:00:00'], true];
    }

    public function test_the_links_are_not_asked_for_while_social_login_is_off(): void
    {
        config(['magic-starter.features' => [Features::emailVerification()]]);
        Schema::drop('social_accounts');

        $this->assertTrue($this->answer($this->account()));
    }

    public function test_a_list_with_its_links_loaded_asks_nothing_per_user(): void
    {
        $this->link($this->account(['email' => 'a@example.com']), ['owner_confirmed' => true]);
        $this->account(['email' => 'b@example.com']);
        $users = EmailGateUser::query()->with('socialAccounts')->orderBy('email')->get();

        DB::enableQueryLog();
        $answers = $users->map(fn (EmailGateUser $user): bool => $user->requiresEmailVerification())->all();

        $this->assertSame([false, true], $answers);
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

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function link(ConcreteUser $user, array $attributes): void
    {
        SocialAccount::query()->create([
            'user_id' => $user->getKey(),
            'provider' => 'google',
            'provider_user_id' => 'sub-' . $user->getKey(),
            ...$attributes,
        ]);
    }
}

class EmailGateUser extends ConcreteUser implements MustVerifyEmailContract
{
    use MustVerifyEmail;
}

final class EmailGateOverridingUser extends EmailGateUser
{
    public function requiresEmailVerification(): bool
    {
        return false;
    }
}
