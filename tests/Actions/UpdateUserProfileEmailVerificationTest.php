<?php

namespace AnilcanCakir\MagicStarter\Tests\Actions;

use AnilcanCakir\MagicStarter\Actions\UpdateUserProfile;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Notifications\VerifyEmailNotification;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use AnilcanCakir\MagicStarter\Traits\MustVerifyEmail;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Contracts\Auth\MustVerifyEmail as MustVerifyEmailContract;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

/**
 * Integration tests for email verification triggered by UpdateUserProfile action.
 *
 * Verifies that changing a user's email correctly nullifies email_verified_at
 * and dispatches a new VerifyEmailNotification when the feature is enabled.
 */
final class UpdateUserProfileEmailVerificationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::reset();
        MagicStarter::useUserModel(UpdateUserProfileVerificationTestUser::class);

        \call_user_func('config', ['database.default' => 'testing']);
        \call_user_func('config', ['database.connections.testing' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]]);

        \call_user_func([\call_user_func('app', 'db.schema'), 'create'], 'users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique()->nullable();
            $table->string('password')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();

        parent::tearDown();
    }

    /**
     * When the user changes their email and the feature is enabled,
     * email_verified_at must be set to null.
     */
    public function test_email_change_nullifies_verified_at_when_feature_enabled(): void
    {
        Notification::fake();

        config(['magic-starter.features' => [Features::emailVerification()]]);

        /** @var UpdateUserProfileVerificationTestUser $user */
        $user = UpdateUserProfileVerificationTestUser::query()->create([
            'name' => 'Eve',
            'email' => 'eve@example.com',
            'email_verified_at' => now(),
        ]);

        $this->assertNotNull($user->email_verified_at);

        $action = new UpdateUserProfile;
        $action->update($user, ['name' => 'Eve', 'email' => 'eve-new@example.com']);

        $user->refresh();

        $this->assertNull($user->email_verified_at);
    }

    /**
     * The shipped user stub mass-assigns only profile fields, so the reset
     * must not depend on `email_verified_at` being fillable: an address that
     * changed and stayed "verified" is a takeover path for anything gated on
     * a verified address.
     */
    public function test_email_change_nullifies_verified_at_on_a_model_with_the_stub_fillable(): void
    {
        Notification::fake();

        config(['magic-starter.features' => [Features::emailVerification()]]);
        MagicStarter::useUserModel(UpdateUserProfileVerificationFillableUser::class);

        $user = new UpdateUserProfileVerificationFillableUser;
        $user->forceFill([
            'name' => 'Ivy',
            'email' => 'ivy@example.com',
            'email_verified_at' => now(),
        ])->save();

        (new UpdateUserProfile)->update($user, ['name' => 'Ivy', 'email' => 'ivy-new@example.com']);

        $user->refresh();

        $this->assertSame('ivy-new@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
    }

    /**
     * When the user changes their email and the feature is enabled,
     * a new VerifyEmailNotification must be dispatched.
     */
    public function test_email_change_sends_new_verification_when_feature_enabled(): void
    {
        Notification::fake();

        config(['magic-starter.features' => [Features::emailVerification()]]);

        /** @var UpdateUserProfileVerificationTestUser $user */
        $user = UpdateUserProfileVerificationTestUser::query()->create([
            'name' => 'Frank',
            'email' => 'frank@example.com',
            'email_verified_at' => now(),
        ]);

        $action = new UpdateUserProfile;
        $action->update($user, ['name' => 'Frank', 'email' => 'frank-new@example.com']);

        Notification::assertSentTo($user, VerifyEmailNotification::class);
    }

    /**
     * When the user submits the same email (no change), email_verified_at
     * must remain intact — verification should not be triggered again.
     */
    public function test_same_email_does_not_nullify_verified_at(): void
    {
        Notification::fake();

        config(['magic-starter.features' => [Features::emailVerification()]]);

        $verifiedAt = now()->subDay();

        /** @var UpdateUserProfileVerificationTestUser $user */
        $user = UpdateUserProfileVerificationTestUser::query()->create([
            'name' => 'Grace',
            'email' => 'grace@example.com',
            'email_verified_at' => $verifiedAt,
        ]);

        $action = new UpdateUserProfile;
        $action->update($user, ['name' => 'Grace Updated', 'email' => 'grace@example.com']);

        $user->refresh();

        $this->assertNotNull($user->email_verified_at);
        Notification::assertNothingSent();
    }

    /**
     * When the email verification feature is disabled, changing the email
     * must not alter email_verified_at or send a notification.
     */
    public function test_email_change_ignored_when_feature_disabled(): void
    {
        Notification::fake();

        config(['magic-starter.features' => []]);

        $verifiedAt = now()->subDay();

        /** @var UpdateUserProfileVerificationTestUser $user */
        $user = UpdateUserProfileVerificationTestUser::query()->create([
            'name' => 'Hank',
            'email' => 'hank@example.com',
            'email_verified_at' => $verifiedAt,
        ]);

        $action = new UpdateUserProfile;
        $action->update($user, ['name' => 'Hank', 'email' => 'hank-new@example.com']);

        $user->refresh();

        $this->assertNotNull($user->email_verified_at);
        Notification::assertNothingSent();
    }

    /**
     * The old address is verified by another request while the change runs, so
     * the loaded user still says unverified and the row no longer does.
     */
    public function test_an_address_changed_while_the_old_one_is_verified_is_unverified(): void
    {
        Notification::fake();
        config(['magic-starter.features' => [Features::emailVerification()]]);
        $user = $this->createUser('ivan@example.com');
        DB::table('users')->update(['email_verified_at' => now()]);

        (new UpdateUserProfile)->update($user, ['email' => 'ivan-new@example.com']);

        $this->assertSame('ivan-new@example.com', $user->email);
        $this->assertTrue($user->wasChanged('email'));
        $this->assertFalse($user->isDirty());
        $this->assertNull($user->fresh()?->email_verified_at);
        Notification::assertSentTo($user, VerifyEmailNotification::class);
    }

    /**
     * A form that posts the address it loaded puts it back over one another
     * request changed and verified meanwhile.
     */
    public function test_an_address_put_back_over_a_verified_one_is_unverified(): void
    {
        Notification::fake();
        config(['magic-starter.features' => [Features::emailVerification()]]);
        $user = $this->createUser('judy@example.com');
        DB::table('users')->update(['email' => 'judy-new@example.com', 'email_verified_at' => now()]);

        (new UpdateUserProfile)->update($user, ['name' => 'Judy', 'email' => 'judy@example.com']);

        $stored = $user->fresh();
        $this->assertSame('judy@example.com', $stored?->email);
        $this->assertNull($stored->email_verified_at);
        Notification::assertSentTo($user, VerifyEmailNotification::class);
    }

    /**
     * An override may set columns of its own before it calls the package's action.
     */
    public function test_what_an_override_set_on_the_user_is_saved_too(): void
    {
        config(['magic-starter.features' => []]);
        $user = $this->createUser('kim@example.com');
        $user->forceFill(['password' => 'set-by-the-override']);

        (new UpdateUserProfile)->update($user, ['name' => 'Kim']);

        $stored = $user->fresh();
        $this->assertSame('Kim', $stored?->name);
        $this->assertSame('set-by-the-override', $stored->password);
    }

    /**
     * A sign-in with the guest's device id during the mail would open the account.
     */
    public function test_a_guest_is_an_account_before_the_confirmation_mail_goes_out(): void
    {
        config(['magic-starter.features' => [Features::emailVerification()]]);
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_guest')->default(false);
            $table->string('device_id')->nullable();
        });
        $user = $this->createUser('old@example.com');
        $user->forceFill(['is_guest' => true, 'device_id' => 'device-1'])->save();
        $seen = null;
        Event::listen(NotificationSending::class, function () use ($user, &$seen): bool {
            $seen = DB::table('users')->where('id', $user->getKey())->first(['is_guest', 'device_id']);

            return false;
        });

        (new UpdateUserProfile)->update($user, [
            'name' => 'User',
            'email' => 'new@example.com',
            'password' => 'Password-123',
            'password_confirmation' => 'Password-123',
        ]);

        $this->assertNotNull($seen);
        $this->assertSame([0, null], [(int) $seen->is_guest, $seen->device_id]);
    }

    public function test_the_caller_keeps_what_it_loaded_beside_the_columns(): void
    {
        $user = $this->createUser('old@example.com');
        $user->setAttribute('posts_count', 3)->syncOriginal();

        (new UpdateUserProfile)->update($user, ['name' => 'Renamed', 'email' => 'old@example.com']);

        $this->assertSame([3, 'Renamed'], [$user->getAttribute('posts_count'), $user->name]);
    }

    public function test_a_save_the_app_stops_is_not_reported_as_a_change(): void
    {
        Notification::fake();
        config(['magic-starter.features' => [Features::emailVerification()]]);
        $user = $this->createUser('old@example.com');
        UpdateUserProfileVerificationTestUser::updating(fn (): bool => false);

        try {
            (new UpdateUserProfile)->update($user, ['name' => 'User', 'email' => 'new@example.com']);
        } finally {
            UpdateUserProfileVerificationTestUser::flushEventListeners();
        }

        $this->assertFalse($user->wasChanged('email'));
        $this->assertSame('old@example.com', $user->fresh()->email);
        Notification::assertNothingSent();
    }

    private function createUser(string $email): UpdateUserProfileVerificationTestUser
    {
        return UpdateUserProfileVerificationTestUser::query()->create([
            'name' => 'User',
            'email' => $email,
            'email_verified_at' => null,
        ]);
    }
}

/**
 * @property string $name
 * @property string|null $email
 * @property string|null $password
 * @property \Illuminate\Support\Carbon|null $email_verified_at
 */
final class UpdateUserProfileVerificationTestUser extends Authenticatable implements AuthenticatableContract, MustVerifyEmailContract
{
    use HasUuids;
    use MustVerifyEmail;
    use Notifiable;

    protected $table = 'users';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'email_verified_at' => 'datetime',
    ];
}

/**
 * The same user with the mass-assignment list of `stubs/models/User.php`.
 */
final class UpdateUserProfileVerificationFillableUser extends Authenticatable implements AuthenticatableContract, MustVerifyEmailContract
{
    use HasUuids;
    use MustVerifyEmail;
    use Notifiable;

    protected $table = 'users';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
    ];
}
