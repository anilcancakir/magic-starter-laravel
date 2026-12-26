<?php

namespace AnilcanCakir\MagicStarter\Tests\Http;

use AnilcanCakir\MagicStarter\Contracts\SchedulesUserDeletion;
use AnilcanCakir\MagicStarter\Http\Controllers\ProfileController;
use AnilcanCakir\MagicStarter\Jobs\PurgeUserNow;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Social\StepUpConfirmations;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteTeam;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteUser;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\HasApiTokens;

/**
 * `DELETE user` with `immediately: true` runs the scheduled path unchanged
 * (refusals, step-up, lock) and then queues the purge instead of waiting out
 * the grace period. Nothing is deleted inside the request.
 */
class ImmediateAccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::useUserModel(ImmediateAccountDeletionTestUser::class);

        config([
            'auth.providers.users.model' => ImmediateAccountDeletionTestUser::class,
            'magic-starter.billing.billable' => 'team',
            'magic-starter.social.cache_store' => null,
        ]);

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->boolean('is_guest')->default(false);
            $table->timestamp('deletion_scheduled_at')->nullable();
            $table->timestamp('orphaned_at')->nullable();
            $table->timestamps();
        });

        Schema::create('teams', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('name');
            $table->boolean('personal_team')->default(false);
            $table->string('plan')->nullable();
            $table->string('plan_status')->nullable();
            $table->string('plan_provider')->nullable();
            $table->timestamps();
        });

        Schema::create('team_user', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('team_id');
            $table->uuid('user_id');
            $table->string('role')->nullable();
            $table->timestamps();
        });

        Schema::create('personal_access_tokens', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuidMorphs('tokenable');
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();
        });

        Route::delete('/user', [ProfileController::class, 'destroy']);

        Queue::fake();
    }

    public function test_immediately_answers_202_and_queues_one_purge_for_the_user(): void
    {
        $user = $this->createUser('now@example.test');
        $user->createToken('device');

        $this->actingAs($user)
            ->deleteJson('/user', [
                'password' => 'Password123',
                'immediately' => true,
            ])
            ->assertStatus(202)
            ->assertJsonPath('data.immediate', true)
            ->assertJsonPath('message', __('magic-starter::social.deletion_immediate'));

        Queue::assertPushed(PurgeUserNow::class, 1);
        Queue::assertPushed(
            PurgeUserNow::class,
            fn (PurgeUserNow $job): bool => $job->userId === $user->getKey(),
        );

        $user = ImmediateAccountDeletionTestUser::query()->find($user->getKey());
        $this->assertNotNull($user, 'Nothing is deleted inside the request.');
        $this->assertNotNull($user->deletion_scheduled_at);
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_the_answer_names_the_day_the_account_is_gone(): void
    {
        $this->travelTo('2026-03-10 23:30:00');
        config(['magic-starter.account_deletion.grace_days' => 30]);

        $this->actingAs($this->createUser('later@example.test'))
            ->deleteJson('/user', ['password' => 'Password123'])
            ->assertStatus(202)
            ->assertJsonPath('data.purge_on', '2026-04-09');

        $this->app['auth']->forgetGuards();

        $this->actingAs($this->createUser('now@example.test'))
            ->deleteJson('/user', ['password' => 'Password123', 'immediately' => true])
            ->assertStatus(202)
            ->assertJsonPath('data.purge_on', '2026-03-10');
    }

    public function test_the_immediate_answer_carries_the_scheduled_date(): void
    {
        $user = $this->createUser('now@example.test');

        $response = $this->actingAs($user)
            ->deleteJson('/user', [
                'password' => 'Password123',
                'immediately' => true,
            ])
            ->assertStatus(202);

        $this->assertNotNull($response->json('data.deletion_scheduled_at'));
    }

    /**
     * A caller that omits the flag, or sends it false, gets exactly the
     * scheduled answer it always got, and nothing is queued.
     */
    public function test_without_immediately_the_scheduled_answer_is_unchanged(): void
    {
        $first = $this->createUser('later@example.test');
        $second = $this->createUser('false@example.test');

        $omitted = $this->actingAs($first)
            ->deleteJson('/user', [
                'password' => 'Password123',
            ])
            ->assertStatus(202)
            ->assertJsonPath('message', __('magic-starter::social.deletion_scheduled', ['days' => 30]));

        $this->app['auth']->forgetGuards();

        $false = $this->actingAs($second)
            ->deleteJson('/user', [
                'password' => 'Password123',
                'immediately' => false,
            ])
            ->assertStatus(202)
            ->assertJsonPath('message', __('magic-starter::social.deletion_scheduled', ['days' => 30]));

        $this->assertSame(['deletion_scheduled_at', 'purge_on'], array_keys($omitted->json('data')));
        $this->assertSame(['deletion_scheduled_at', 'purge_on'], array_keys($false->json('data')));
        Queue::assertNothingPushed();
    }

    public function test_an_owner_of_a_shared_team_is_refused_and_nothing_is_queued(): void
    {
        $user = $this->createUser('owner@example.test');
        $team = $this->createTeam($user, 'Shared');
        $team->users()->attach($this->createUser('member@example.test')->getKey(), ['role' => 'member']);
        $user->createToken('device');

        $this->actingAs($user)
            ->deleteJson('/user', [
                'password' => 'Password123',
                'immediately' => true,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'owns_shared_teams')
            ->assertJsonPath('team_ids', [(string) $team->getKey()]);

        Queue::assertNothingPushed();
        $this->assertNull($user->refresh()->deletion_scheduled_at);
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_a_password_less_account_without_proof_must_step_up_and_nothing_is_queued(): void
    {
        $user = ImmediateAccountDeletionTestUser::query()->create([
            'name' => 'Social',
            'email' => 'social@example.test',
            'password' => null,
        ]);

        $this->actingAs($user)
            ->deleteJson('/user', [
                'immediately' => true,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'step_up_required');

        Queue::assertNothingPushed();
        $this->assertNull($user->refresh()->deletion_scheduled_at);
    }

    public function test_a_non_boolean_immediately_is_refused_and_nothing_is_scheduled(): void
    {
        $user = $this->createUser('typo@example.test');

        $this->actingAs($user)
            ->deleteJson('/user', [
                'password' => 'Password123',
                'immediately' => 'soon',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['immediately']);

        Queue::assertNothingPushed();
        $this->assertNull($user->refresh()->deletion_scheduled_at);
    }

    public function test_a_disallowed_immediately_is_refused_and_nothing_changes(): void
    {
        config(['magic-starter.account_deletion.allow_immediate' => false]);
        $user = $this->createUser('keep@example.test');
        $user->createToken('device');

        $this->actingAs($user)
            ->deleteJson('/user', [
                'password' => 'Password123',
                'immediately' => true,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'immediately' => __('magic-starter::social.immediate_deletion_not_allowed'),
            ]);

        Queue::assertNothingPushed();
        $this->assertNull($user->refresh()->deletion_scheduled_at);
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_a_disallowed_immediately_does_not_tell_whether_the_password_was_right(): void
    {
        config(['magic-starter.account_deletion.allow_immediate' => false]);
        $user = $this->createUser('oracle@example.test');

        $right = $this->actingAs($user)
            ->deleteJson('/user', [
                'password' => 'Password123',
                'immediately' => true,
            ])
            ->assertStatus(422);

        $wrong = $this->actingAs($user)
            ->deleteJson('/user', [
                'password' => 'not-the-password',
                'immediately' => true,
            ])
            ->assertStatus(422)
            ->assertJsonMissingValidationErrors(['password']);

        $this->assertSame($right->getContent(), $wrong->getContent());
    }

    public function test_a_disallowed_immediately_leaves_the_confirmation_token_spendable(): void
    {
        config([
            'magic-starter.account_deletion.allow_immediate' => false,
            'magic-starter.social.cache_store' => 'array',
            'app.key' => 'base64:' . base64_encode(str_repeat('k', 32)),
        ]);
        $user = ImmediateAccountDeletionTestUser::query()->create([
            'name' => 'Social',
            'email' => 'social@example.test',
            'password' => null,
        ]);
        $token = app(StepUpConfirmations::class)->mint($user);

        $this->actingAs($user)
            ->deleteJson('/user', [
                'confirmation_token' => $token,
                'immediately' => true,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['immediately'])
            ->assertJsonMissingPath('code');

        $this->actingAs($user)
            ->deleteJson('/user', [
                'confirmation_token' => $token,
            ])
            ->assertStatus(202);
    }

    public function test_a_disallowed_immediately_leaves_the_scheduled_path_as_it_was(): void
    {
        config(['magic-starter.account_deletion.allow_immediate' => false]);
        $first = $this->createUser('later@example.test');
        $second = $this->createUser('false@example.test');

        $omitted = $this->actingAs($first)
            ->deleteJson('/user', [
                'password' => 'Password123',
            ])
            ->assertStatus(202)
            ->assertJsonPath('message', __('magic-starter::social.deletion_scheduled', ['days' => 30]));

        $this->app['auth']->forgetGuards();

        $false = $this->actingAs($second)
            ->deleteJson('/user', [
                'password' => 'Password123',
                'immediately' => false,
            ])
            ->assertStatus(202)
            ->assertJsonPath('message', __('magic-starter::social.deletion_scheduled', ['days' => 30]));

        $this->assertSame(['deletion_scheduled_at', 'purge_on'], array_keys($omitted->json('data')));
        $this->assertSame(['deletion_scheduled_at', 'purge_on'], array_keys($false->json('data')));
        $this->assertNotNull($first->refresh()->deletion_scheduled_at);
        Queue::assertNothingPushed();
    }

    public function test_no_grace_period_does_not_bring_the_immediate_choice_back(): void
    {
        config([
            'magic-starter.account_deletion.allow_immediate' => false,
            'magic-starter.account_deletion.grace_days' => 0,
        ]);
        $user = $this->createUser('zero@example.test');

        $this->actingAs($user)
            ->deleteJson('/user', [
                'password' => 'Password123',
                'immediately' => true,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['immediately']);

        $this->actingAs($user)
            ->deleteJson('/user', [
                'password' => 'Password123',
            ])
            ->assertStatus(202);

        $this->assertNotNull($user->refresh()->deletion_scheduled_at);
        Queue::assertNothingPushed();
    }

    public function test_a_guest_can_delete_at_once_in_both_settings(): void
    {
        foreach ([true, false] as $allowed) {
            config(['magic-starter.account_deletion.allow_immediate' => $allowed]);
            $guest = ImmediateAccountDeletionTestUser::query()->forceCreate([
                'name' => 'Guest',
                'is_guest' => true,
            ]);

            $this->actingAs($guest)
                ->deleteJson('/user', [
                    'immediately' => true,
                ])
                ->assertStatus(202)
                ->assertJsonPath('data.immediate', true);

            $this->app['auth']->forgetGuards();
        }

        Queue::assertPushed(PurgeUserNow::class, 2);
    }

    public function test_a_guest_with_a_password_is_refused_like_any_account(): void
    {
        config(['magic-starter.account_deletion.allow_immediate' => false]);
        $guest = ImmediateAccountDeletionTestUser::query()->forceCreate([
            'name' => 'Guest',
            'password' => Hash::make('Password123'),
            'is_guest' => true,
        ]);

        $this->actingAs($guest)
            ->deleteJson('/user', [
                'password' => 'Password123',
                'immediately' => true,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['immediately']);

        Queue::assertNothingPushed();
        $this->assertNull($guest->refresh()->deletion_scheduled_at);
    }

    public function test_the_string_false_in_the_config_refuses_too(): void
    {
        config(['magic-starter.account_deletion.allow_immediate' => 'false']);
        $user = $this->createUser('string@example.test');

        $this->actingAs($user)
            ->deleteJson('/user', [
                'password' => 'Password123',
                'immediately' => true,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['immediately']);

        Queue::assertNothingPushed();
    }

    public function test_the_shipped_config_reads_the_env_variable_as_a_boolean(): void
    {
        $variable = 'MAGIC_STARTER_ACCOUNT_DELETION_ALLOW_IMMEDIATE';
        $read = static function (): mixed {
            $shipped = require __DIR__ . '/../../config/magic-starter.php';

            return $shipped['account_deletion']['allow_immediate'];
        };

        $this->assertTrue($read(), 'Unset leaves immediate deletion on.');

        $expected = [
            'false' => false,
            'off' => false,
            'no' => false,
            '0' => false,
            'true' => true,
            'on' => true,
            '1' => true,
        ];

        foreach ($expected as $value => $allowed) {
            $_SERVER[$variable] = (string) $value;

            try {
                $this->assertSame($allowed, $read(), "The env value [{$value}].");
            } finally {
                unset($_SERVER[$variable]);
            }
        }
    }

    /**
     * A config file published before the key existed replaces the whole
     * `account_deletion` array, so the key is absent rather than true.
     */
    public function test_a_published_config_without_the_key_still_allows_immediately(): void
    {
        config(['magic-starter.account_deletion' => ['grace_days' => 30]]);
        $user = $this->createUser('old@example.test');

        $this->actingAs($user)
            ->deleteJson('/user', [
                'password' => 'Password123',
                'immediately' => true,
            ])
            ->assertStatus(202)
            ->assertJsonPath('data.immediate', true);
    }

    public function test_the_refusal_does_not_reach_a_deletion_the_host_schedules_itself(): void
    {
        config(['magic-starter.account_deletion.allow_immediate' => false]);
        $user = $this->createUser('staff@example.test');

        app(SchedulesUserDeletion::class)->schedule($user, immediately: true);

        Queue::assertPushed(PurgeUserNow::class, 1);
    }

    public function test_the_refusal_is_translated_in_every_shipped_language(): void
    {
        $key = 'magic-starter::social.immediate_deletion_not_allowed';

        foreach (['en', 'tr'] as $locale) {
            $this->assertNotSame($key, __($key, [], $locale));
        }

        $this->assertNotSame(__($key, [], 'en'), __($key, [], 'tr'));
    }

    private function createUser(string $email): ImmediateAccountDeletionTestUser
    {
        return ImmediateAccountDeletionTestUser::query()->create([
            'name' => 'User',
            'email' => $email,
            'password' => Hash::make('Password123'),
        ]);
    }

    private function createTeam(Model $owner, string $name): ConcreteTeam
    {
        $team = ConcreteTeam::query()->forceCreate([
            'user_id' => $owner->getKey(),
            'name' => $name,
        ]);
        $team->users()->attach($owner->getKey(), ['role' => 'owner']);

        return $team;
    }
}

/**
 * A user that can hold Sanctum tokens, which `ConcreteUser` cannot.
 */
class ImmediateAccountDeletionTestUser extends ConcreteUser
{
    use HasApiTokens;
}
