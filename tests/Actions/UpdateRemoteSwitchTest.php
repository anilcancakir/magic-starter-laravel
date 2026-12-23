<?php

namespace AnilcanCakir\MagicStarter\Tests\Actions;

use AnilcanCakir\MagicStarter\Contracts\UpdatesRemoteSwitches;
use AnilcanCakir\MagicStarter\Enums\ClientPlatform;
use AnilcanCakir\MagicStarter\Enums\RemoteSwitchState;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Models\RemoteSwitch;
use AnilcanCakir\MagicStarter\Models\RemoteSwitchChange;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitchRegistry;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteUser;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * The one write path of a switch: what it refuses, and that a change and its history row are
 * stored together or not at all.
 */
class UpdateRemoteSwitchTest extends TestCase
{
    private ConcreteUser $staff;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'create_users_table.php',
            'create_remote_switches_table.php',
            'create_remote_switch_changes_table.php',
        ] as $migration) {
            $this->artisan('migrate', [
                '--path' => __DIR__ . '/../../database/migrations/' . $migration,
                '--realpath' => true,
            ]);
        }

        config([
            'magic-starter.features' => [Features::remoteSwitches()],
            'magic-starter.supported_locales' => ['en', 'tr'],
        ]);

        $this->app->make(RemoteSwitchRegistry::class)->define('photo_upload', 'Photo upload', true);

        $this->staff = ConcreteUser::query()->create([
            'name' => 'Staff',
            'email' => 'staff@example.com',
            'password' => 'secret',
        ]);
    }

    protected function tearDown(): void
    {
        RemoteSwitchChange::flushEventListeners();

        parent::tearDown();
    }

    public function test_it_turns_a_switch_off_for_platforms_and_builds_with_a_reason(): void
    {
        $switch = $this->update([
            'state' => 'off_for_platforms',
            // A repeated order must not read as a change, so platforms are stored in enum order.
            'platforms' => ['android', 'ios'],
            'min_build' => '10',
            'max_build' => 20,
            'reason' => ['en' => 'Back soon.', 'tr' => ''],
        ]);

        $switch = $switch->fresh();
        $this->assertSame(RemoteSwitchState::OFF_FOR_PLATFORMS, $switch->state);
        $this->assertSame([ClientPlatform::IOS->value, ClientPlatform::ANDROID->value], $switch->platforms);
        $this->assertSame(10, $switch->min_build);
        $this->assertSame(20, $switch->max_build);
        $this->assertSame(['en' => 'Back soon.'], $switch->reason);
    }

    public function test_each_change_records_who_when_and_both_states(): void
    {
        $this->update(['state' => RemoteSwitchState::OFF, 'reason' => ['en' => 'Back soon.']]);

        $change = RemoteSwitchChange::query()->sole();
        $this->assertSame('photo_upload', $change->key);
        $this->assertTrue($change->actor->is($this->staff));
        $this->assertNotNull($change->created_at);
        $this->assertSame('on', $change->old_state['state']);
        $this->assertSame('off', $change->new_state['state']);
        $this->assertSame(['en' => 'Back soon.'], $change->new_state['reason']);

        $this->update(['state' => 'on']);

        $this->assertSame(2, RemoteSwitchChange::query()->count());
        $last = RemoteSwitchChange::query()->get()->firstWhere('new_state.state', 'on');
        $this->assertSame('off', $last->old_state['state']);
        $this->assertSame(1, RemoteSwitch::query()->count());
    }

    public function test_turning_a_switch_on_clears_its_rule_and_reason(): void
    {
        $this->update(['state' => 'off_for_platforms', 'platforms' => ['ios'], 'min_build' => 3]);
        $switch = $this->update(['state' => 'on', 'reason' => ['en' => 'Ignored.']])->fresh();

        $this->assertNull($switch->platforms);
        $this->assertNull($switch->min_build);
        $this->assertNull($switch->reason);
    }

    public function test_saving_the_same_state_again_records_nothing(): void
    {
        $input = ['state' => 'off', 'reason' => ['tr' => 'Bakımda.', 'en' => 'Back soon.']];

        $this->update($input);
        $this->update($input);

        $this->assertSame(1, RemoteSwitchChange::query()->count());
    }

    public function test_turning_on_an_untouched_switch_writes_nothing(): void
    {
        $switch = $this->update(['state' => 'on']);

        $this->assertSame('photo_upload', $switch->key);
        $this->assertSame(RemoteSwitchState::ON, $switch->state);
        $this->assertSame(0, RemoteSwitch::query()->count());
        $this->assertSame(0, RemoteSwitchChange::query()->count());
    }

    public function test_the_first_save_of_a_key_never_fails_on_a_row_written_meanwhile(): void
    {
        DB::enableQueryLog();
        $switch = $this->update(['state' => 'off']);

        $insert = collect(DB::getQueryLog())->pluck('query')->first(
            static fn (string $sql): bool => str_contains($sql, 'insert') && str_contains($sql, 'remote_switches'),
        );
        $this->assertMatchesRegularExpression('/insert or ignore|on conflict do nothing|insert ignore/', $insert);
        $this->assertTrue(Str::isUuid((string) $switch->getKey()));
        $this->assertNotNull($switch->created_at);
    }

    public function test_a_change_made_since_the_rule_was_loaded_is_not_overwritten(): void
    {
        $loaded = $this->update(['state' => 'off_for_platforms', 'platforms' => ['ios']])->rule()->hash();
        $this->update(['state' => 'off']);

        try {
            $this->update([
                'state' => 'off_for_platforms',
                'platforms' => ['ios'],
                'reason' => ['en' => 'Back soon.'],
                'loaded_rule_hash' => $loaded,
            ]);
            $this->fail('The stale save was not refused.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                __('magic-starter::admin_switches.refusals.changed_since_loaded'),
                $exception->errors()['state'][0],
            );
        }

        $switch = RemoteSwitch::query()->sole();
        $this->assertSame(RemoteSwitchState::OFF, $switch->state);
        $this->assertSame(2, RemoteSwitchChange::query()->count());

        $this->update(['state' => 'on', 'loaded_rule_hash' => $switch->rule()->hash()]);
        $this->assertSame(RemoteSwitchState::ON, $switch->refresh()->state);
    }

    public function test_a_loaded_hash_that_is_sent_empty_is_refused(): void
    {
        $this->expectException(ValidationException::class);

        $this->update(['state' => 'off', 'loaded_rule_hash' => null]);
    }

    public function test_a_failed_history_write_rolls_the_change_back(): void
    {
        RemoteSwitchChange::creating(static fn () => throw new RuntimeException('History down.'));

        try {
            $this->update(['state' => 'off']);
            $this->fail('The history failure did not propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('History down.', $exception->getMessage());
        }

        $this->assertSame(0, RemoteSwitch::query()->count());
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function refusedInput(): array
    {
        $platforms = ['state' => 'off_for_platforms', 'platforms' => ['ios']];

        return [
            'unregistered key' => ['key', ['key' => 'retired', 'state' => 'off']],
            'key that is not text' => ['key', ['key' => ['photo_upload'], 'state' => 'off']],
            'missing state' => ['state', []],
            'unknown state' => ['state', ['state' => 'paused']],
            'platform rule without a platform' => ['platforms', ['state' => 'off_for_platforms']],
            'unknown platform' => ['platforms.0', ['state' => 'off_for_platforms', 'platforms' => ['windows']]],
            'repeated platform' => ['platforms.0', ['state' => 'off_for_platforms', 'platforms' => ['ios', 'ios']]],
            'platforms on an all-clients rule' => ['platforms', ['state' => 'off', 'platforms' => ['ios']]],
            'range on an all-clients rule' => ['min_build', ['state' => 'off', 'min_build' => 5]],
            'build of zero' => ['min_build', [...$platforms, 'min_build' => 0]],
            'build above the column' => ['max_build', [...$platforms, 'max_build' => 2147483648]],
            'range that ends before it starts' => ['max_build', [...$platforms, 'min_build' => 9, 'max_build' => 8]],
            'unsupported locale' => ['reason', ['state' => 'off', 'reason' => ['de' => 'Bald zurück.']]],
            'reason too long' => ['reason.en', ['state' => 'off', 'reason' => ['en' => str_repeat('a', 501)]]],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    #[DataProvider('refusedInput')]
    public function test_it_refuses_input_that_would_not_mean_what_it_says(string $field, array $input): void
    {
        try {
            $this->update($input);
            $this->fail('The input was not refused.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }

        $this->assertSame(0, RemoteSwitch::query()->count());
        $this->assertSame(0, RemoteSwitchChange::query()->count());
    }

    public function test_the_history_outlives_the_staff_account(): void
    {
        $this->update(['state' => 'off']);

        $this->assertSame('users', RemoteSwitchChange::query()->sole()->actor()->getRelated()->getTable());
        $this->assertTrue(Str::isUuid((string) RemoteSwitchChange::query()->sole()->changed_by));

        $this->staff->delete();

        $change = RemoteSwitchChange::query()->sole();
        $this->assertNull($change->actor);
        $this->assertSame('off', $change->new_state['state']);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function update(array $input): RemoteSwitch
    {
        return $this->app->make(UpdatesRemoteSwitches::class)->update($this->staff, [
            'key' => 'photo_upload',
            ...$input,
        ]);
    }
}
