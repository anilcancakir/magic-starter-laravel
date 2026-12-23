<?php

namespace AnilcanCakir\MagicStarter\Tests\Http;

use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Notifications\VerifyEmailNotification;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use AnilcanCakir\MagicStarter\Traits\MustVerifyEmail as VerifiesEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\SanctumServiceProvider;

/**
 * `PUT user/profile` is limited where it changes the email address or the phone number, and only there.
 */
final class ContactChangeLimitTest extends TestCase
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
        $app['config']->set('auth.providers.users.model', ContactChangeLimitTestUser::class);
        $app['config']->set('magic-starter.models.user', ContactChangeLimitTestUser::class);
        $app['config']->set('magic-starter.features', [
            Features::emailVerification(),
            Features::extendedProfile(),
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::useUserModel(ContactChangeLimitTestUser::class);
        Notification::fake();

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->nullable()->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('phone')->nullable();
            $table->string('password')->nullable();
            $table->rememberToken();
            $table->boolean('is_guest')->default(false);
            $table->string('locale')->default('en');
            $table->string('timezone')->default('UTC');
            $table->timestamps();
        });

        (require __DIR__ . '/../../database/migrations/create_personal_access_tokens_table.php')->up();
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();

        parent::tearDown();
    }

    public function test_an_account_changes_its_address_five_times_an_hour_whatever_the_session(): void
    {
        $this->freezeSecond();
        $user = $this->makeUser('ada@example.com');

        foreach (range(1, 5) as $number) {
            $this->save($user, ['email' => "ada{$number}@example.com"], "198.51.100.{$number}")->assertOk();
        }

        $this->save($user, ['email' => 'ada6@example.com'])
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', 3600);
        $this->assertSame('ada5@example.com', $user->refresh()->email);
        Notification::assertSentToTimes($user, VerifyEmailNotification::class, 5);

        $this->travel(1)->hours();
        $this->save($user, ['email' => 'ada6@example.com'])->assertOk();
    }

    public function test_the_address_and_the_phone_share_the_limit_which_follows_the_config(): void
    {
        config(['magic-starter.profile.contact_changes_per_hour' => 2]);
        $user = $this->makeUser('ada@example.com');

        $this->save($user, ['phone' => '+14155552671'])->assertOk();
        $this->save($user, ['email' => 'new@example.com'])->assertOk();

        $this->save($user, ['phone' => '+14155552672'])->assertTooManyRequests();
    }

    public function test_an_address_that_is_refused_counts_too(): void
    {
        config(['magic-starter.profile.contact_changes_per_hour' => 1]);
        $user = $this->makeUser('ada@example.com');
        $this->makeUser('taken@example.com');

        $this->save($user, ['email' => 'taken@example.com'])->assertUnprocessable();
        $this->save($user, ['email' => 'free@example.com'])->assertTooManyRequests();
    }

    public function test_everything_else_stays_free_before_and_after_the_limit(): void
    {
        config(['magic-starter.profile.contact_changes_per_hour' => 1]);
        $user = $this->makeUser('ada@example.com', '+14155552671');
        $unchanged = [
            'name' => 'Ada Lovelace',
            'locale' => 'en',
            'timezone' => 'Europe/Istanbul',
            'email' => ' ADA@example.com',
            'phone' => '+14155552671',
        ];

        foreach (range(1, 3) as $ignored) {
            $this->save($user, $unchanged)->assertOk();
        }

        $this->save($user, ['phone' => '+14155552672'])->assertOk();
        $this->save($user, ['phone' => '+14155552673'])->assertTooManyRequests();

        $this->save($user, [...$unchanged, 'phone' => '+14155552672'])->assertOk();
        $this->save($user, ['name' => 'Countess'])->assertOk();
    }

    public function test_a_phone_the_endpoint_ignores_does_not_count(): void
    {
        config([
            // A phone code signs in, but only the extended profile saves a number.
            'magic-starter.features' => [Features::emailVerification(), Features::phoneOtp()],
            'magic-starter.profile.contact_changes_per_hour' => 1,
        ]);
        $user = $this->makeUser('ada@example.com');

        foreach (range(1, 2) as $ignored) {
            $this->save($user, ['phone' => '+14155552671'])->assertOk();
        }
    }

    public function test_another_account_and_a_token_that_is_refused_leave_the_limit_alone(): void
    {
        config([
            'magic-starter.profile.contact_changes_per_hour' => 1,
            'magic-starter.required_ability' => 'app',
        ]);
        $ada = $this->makeUser('ada@example.com');
        $grace = $this->makeUser('grace@example.com');

        $this->save($ada, ['email' => 'one@example.com'], abilities: ['other'])->assertForbidden();
        $this->save($grace, ['email' => 'two@example.com'])->assertOk();

        $this->save($ada, ['email' => 'three@example.com'])->assertOk();
    }

    private function makeUser(string $email, ?string $phone = null): ContactChangeLimitTestUser
    {
        return ContactChangeLimitTestUser::query()->create([
            'name' => 'Ada',
            'email' => $email,
            'phone' => $phone,
        ]);
    }

    /**
     * Save the profile from a session of its own.
     *
     * @param  array<string, mixed>  $input
     * @param  list<string>  $abilities
     */
    private function save(
        ContactChangeLimitTestUser $user,
        array $input,
        string $address = '203.0.113.7',
        array $abilities = ['*'],
    ): TestResponse {
        Auth::forgetGuards();

        return $this->withServerVariables(['REMOTE_ADDR' => $address])
            ->withToken($user->createToken('test', $abilities)->plainTextToken)
            ->putJson('/user/profile', $input);
    }
}

/**
 * @property string $id
 * @property string|null $email
 */
final class ContactChangeLimitTestUser extends Authenticatable implements MustVerifyEmail
{
    use HasApiTokens;
    use HasUuids;
    use Notifiable;
    use VerifiesEmail;

    protected $table = 'users';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
        ];
    }
}
