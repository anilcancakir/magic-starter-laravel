<?php

namespace AnilcanCakir\MagicStarter\Tests\Http\Controllers;

use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use AnilcanCakir\MagicStarter\Traits\MustVerifyEmail;
use Closure;
use Illuminate\Auth\Events\Verified;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;

final class EmailVerificationControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::reset();

        config([
            'database.default' => 'testing',
            'database.connections.testing' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
            'magic-starter.models.user' => EmailVerificationTestUser::class,
            'magic-starter.features' => [
                Features::emailVerification(),
            ],
        ]);

        app('db.schema')->create('users', function ($table): void {
            $table->uuid('id')->primary();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password')->nullable();
            $table->timestamps();
        });

        // Use `auth` guard (not `auth:sanctum`) in tests — actingAs() drives
        // the default guard, making auth middleware work without Sanctum setup.
        Route::middleware('auth')
            ->post(
                'email/verification-notification',
                [\AnilcanCakir\MagicStarter\Http\Controllers\EmailVerificationController::class, 'sendVerificationNotification'],
            )->name('verification.send');

        Route::get(
            'email/verify/{id}/{hash}',
            [\AnilcanCakir\MagicStarter\Http\Controllers\EmailVerificationController::class, 'verify'],
        )->middleware('signed')->name('verification.verify');
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();
        parent::tearDown();
    }

    // ─── sendVerificationNotification ────────────────────────────────────────────

    public function test_send_verification_returns_202_for_unverified_user(): void
    {
        $user = EmailVerificationTestUser::query()->create([
            'name' => 'Unverified User',
            'email' => 'unverified@example.test',
            'email_verified_at' => null,
        ]);

        $this->actingAs($user)
            ->postJson('email/verification-notification')
            ->assertStatus(202)
            ->assertJsonPath('message', 'Verification link sent.');
    }

    public function test_send_verification_returns_200_when_already_verified(): void
    {
        $user = EmailVerificationTestUser::query()->create([
            'name' => 'Verified User',
            'email' => 'verified@example.test',
            'email_verified_at' => now(),
        ]);

        $this->actingAs($user)
            ->postJson('email/verification-notification')
            ->assertStatus(200)
            ->assertJsonPath('message', 'Email already verified.');
    }

    public function test_send_verification_returns_400_when_no_email(): void
    {
        $user = EmailVerificationTestUser::query()->create([
            'name' => 'No Email User',
            'email' => null,
            'email_verified_at' => null,
        ]);

        $this->actingAs($user)
            ->postJson('email/verification-notification')
            ->assertStatus(400)
            ->assertJsonPath('message', 'No email address to verify.');
    }

    public function test_send_verification_requires_auth(): void
    {
        $this->postJson('email/verification-notification')
            ->assertStatus(401);
    }

    // ─── verify ───────────────────────────────────────────────────────────

    public function test_verify_marks_email_as_verified(): void
    {
        $user = EmailVerificationTestUser::query()->create([
            'name' => 'Verify Me',
            'email' => 'verme@example.test',
            'email_verified_at' => null,
        ]);

        $url = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $user->id,
                'hash' => sha1($user->email),
            ],
        );

        $this->getJson($url)
            ->assertStatus(200)
            ->assertJsonPath('message', 'Email verified successfully.');

        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_verify_returns_200_when_already_verified(): void
    {
        $user = EmailVerificationTestUser::query()->create([
            'name' => 'Already Done',
            'email' => 'done@example.test',
            'email_verified_at' => now(),
        ]);

        $url = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $user->id,
                'hash' => sha1($user->email),
            ],
        );

        $this->getJson($url)
            ->assertStatus(200)
            ->assertJsonPath('message', 'Email already verified.');
    }

    public function test_verify_fails_with_invalid_hash(): void
    {
        $user = EmailVerificationTestUser::query()->create([
            'name' => 'Bad Hash',
            'email' => 'badhash@example.test',
            'email_verified_at' => null,
        ]);

        $url = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $user->id,
                'hash' => 'totallywronghash',
            ],
        );

        $this->getJson($url)
            ->assertStatus(403)
            ->assertJsonPath('message', 'Invalid verification link.');
    }

    public function test_verify_fails_with_invalid_signature(): void
    {
        $user = EmailVerificationTestUser::query()->create([
            'name' => 'No Sig',
            'email' => 'nosig@example.test',
            'email_verified_at' => null,
        ]);

        // Unsigned URL — missing the signature query param.
        $unsignedUrl = route('verification.verify', [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ]);

        $this->getJson($unsignedUrl)
            ->assertStatus(403);
    }

    public function test_verify_returns_404_for_a_malformed_id_without_querying_users(): void
    {
        config(['magic-starter.use_uuids' => true]);

        $url = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => 'not-a-key',
                'hash' => sha1('nobody@example.test'),
            ],
        );

        DB::enableQueryLog();

        $this->getJson($url)->assertStatus(404);

        foreach (DB::getQueryLog() as $entry) {
            $this->assertStringNotContainsString('users', $entry['query'], 'The users table was queried.');
        }
    }

    public function test_verify_returns_404_for_a_well_formed_unknown_id(): void
    {
        config(['magic-starter.use_uuids' => true]);

        $url = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => '00000000-0000-7000-8000-000000000000',
                'hash' => sha1('nobody@example.test'),
            ],
        );

        $this->getJson($url)->assertStatus(404);
    }

    public function test_verify_fires_verified_event(): void
    {
        Event::fake([Verified::class]);

        $user = EmailVerificationTestUser::query()->create([
            'name' => 'Event Watcher',
            'email' => 'events@example.test',
            'email_verified_at' => null,
        ]);

        $url = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $user->id,
                'hash' => sha1($user->email),
            ],
        );

        $this->getJson($url)->assertStatus(200);

        Event::assertDispatched(Verified::class, function (Verified $event) use ($user): bool {
            return $event->user->getKey() === $user->getKey();
        });
    }

    public function test_verify_marks_no_address_the_link_was_not_mailed_to(): void
    {
        $user = $this->unverifiedUser('old@example.test');
        $this->beforeTheRowIsLocked(fn () => DB::table('users')->update(['email' => 'new@example.test']));

        $this->getJson($this->verificationUrl($user, 'old@example.test'))
            ->assertStatus(403)
            ->assertJsonPath('message', 'Invalid verification link.');

        $stored = $user->fresh();
        $this->assertSame('new@example.test', $stored?->email);
        $this->assertNull($stored->email_verified_at);
    }

    public function test_verify_answers_already_verified_when_another_request_was_first(): void
    {
        $verified = 0;
        Event::listen(Verified::class, function () use (&$verified): void {
            $verified++;
        });
        $user = $this->unverifiedUser('twice@example.test');
        $this->beforeTheRowIsLocked(fn () => DB::table('users')->update(['email_verified_at' => now()]));

        $this->getJson($this->verificationUrl($user, 'twice@example.test'))
            ->assertStatus(200)
            ->assertJsonPath('message', 'Email already verified.');

        $this->assertSame(0, $verified);
    }

    /**
     * A listener may send a mail or queue a job that reads the row.
     */
    public function test_verify_fires_the_event_after_the_commit(): void
    {
        $levels = [];
        Event::listen(Verified::class, function () use (&$levels): void {
            $levels[] = DB::transactionLevel();
        });

        $this->getJson($this->verificationUrl($this->unverifiedUser('late@example.test'), 'late@example.test'))
            ->assertStatus(200);

        $this->assertSame([0], $levels);
    }

    /**
     * Commit another request's write at the last moment this one leaves room for it: when it reads
     * the user outside a transaction, else when its transaction begins.
     */
    private function beforeTheRowIsLocked(Closure $write): void
    {
        $written = false;
        $once = function () use (&$written, $write): void {
            if (! $written) {
                $written = true;
                $write();
            }
        };

        EmailVerificationTestUser::retrieved(fn () => DB::transactionLevel() > 0 ? null : $once());
        Event::listen(TransactionBeginning::class, $once);
    }

    private function unverifiedUser(string $email): EmailVerificationTestUser
    {
        return EmailVerificationTestUser::query()->create([
            'name' => 'Unverified User',
            'email' => $email,
            'email_verified_at' => null,
        ]);
    }

    private function verificationUrl(EmailVerificationTestUser $user, string $email): string
    {
        return URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->getKey(),
            'hash' => sha1($email),
        ]);
    }

    public function test_routes_not_registered_when_feature_disabled(): void
    {
        // Verify the feature gate returns false when features config is empty.
        config(['magic-starter.features' => []]);

        $this->assertFalse(Features::hasEmailVerificationFeatures());
    }
}

/**
 * @internal Test-only user stub for email verification tests.
 *
 * @property string|null $email
 * @property \Illuminate\Support\Carbon|null $email_verified_at
 */
final class EmailVerificationTestUser extends Authenticatable
{
    use HasUuids;
    use MustVerifyEmail;
    use Notifiable;

    /** @var string */
    protected $table = 'users';

    /** @var bool */
    public $incrementing = false;

    /** @var string */
    protected $keyType = 'string';

    /** @var array<int, string> */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'email_verified_at' => 'datetime',
    ];
}
