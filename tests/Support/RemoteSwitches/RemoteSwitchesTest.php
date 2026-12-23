<?php

namespace AnilcanCakir\MagicStarter\Tests\Support\RemoteSwitches;

use AnilcanCakir\MagicStarter\Enums\ClientPlatform;
use AnilcanCakir\MagicStarter\Enums\RemoteSwitchState;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Models\RemoteSwitch;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\ClientContext;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitches;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitchRegistry;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;

/**
 * Locks how a switch is judged for a caller: the all-clients rule holds whatever the caller
 * claims, a platform or build rule needs the headers to match, and a failed read answers what
 * each switch was registered with.
 *
 * No `RefreshDatabase`, like PromptResolverTest: the dropped-table case must not run inside a
 * transaction PostgreSQL would poison.
 */
class RemoteSwitchesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The unreadable-switches warning is once per PROCESS.
        (new ReflectionProperty(RemoteSwitches::class, 'warnedUnreadable'))->setValue(null, false);

        $this->artisan('migrate', [
            '--path' => __DIR__ . '/../../../database/migrations/create_remote_switches_table.php',
            '--realpath' => true,
        ]);

        config(['magic-starter.features' => [Features::remoteSwitches()]]);

        $registry = $this->app->make(RemoteSwitchRegistry::class);
        $registry->define(key: 'photo_upload', label: 'Photo upload', failClosed: true);
        $registry->define(key: 'comments', label: 'Comments', failClosed: false);
    }

    public function test_a_switch_nobody_touched_is_on(): void
    {
        $this->assertTrue($this->isOn(null));
        $this->assertSame([], $this->switches()->offFor(null));
    }

    public function test_a_switch_turned_back_on_is_on(): void
    {
        $this->store(['state' => RemoteSwitchState::ON]);

        $this->assertTrue($this->isOn(null));
    }

    public function test_the_all_clients_rule_holds_for_every_caller(): void
    {
        $this->store(['state' => RemoteSwitchState::OFF]);

        $this->assertFalse($this->isOn(null));
        $this->assertFalse($this->isOn(new ClientContext(null, null)));

        foreach (ClientPlatform::cases() as $platform) {
            $this->assertFalse($this->isOn(new ClientContext($platform, 2147483647)));
        }
    }

    public function test_a_platform_rule_needs_a_matching_platform(): void
    {
        $this->store([
            'state' => RemoteSwitchState::OFF_FOR_PLATFORMS,
            'platforms' => ['ios', 'web'],
        ]);

        $this->assertFalse($this->isOn(new ClientContext(ClientPlatform::IOS, null)));
        $this->assertFalse($this->isOn(new ClientContext(ClientPlatform::WEB, 5)));
        $this->assertTrue($this->isOn(new ClientContext(ClientPlatform::ANDROID, 5)));
        $this->assertTrue($this->isOn(new ClientContext(null, 5)));
        $this->assertTrue($this->isOn(null));
    }

    /**
     * @return array<string, array{int|null, int|null, int|null, bool}>
     */
    public static function builds(): array
    {
        return [
            'below the range' => [10, 20, 9, true],
            'first build of the range' => [10, 20, 10, false],
            'inside the range' => [10, 20, 15, false],
            'last build of the range' => [10, 20, 20, false],
            'above the range' => [10, 20, 21, true],
            'no build header' => [10, 20, null, true],
            'below an open end' => [10, null, 9, true],
            'above an open end' => [10, null, 999, false],
            'inside an open start' => [null, 20, 1, false],
            'above an open start' => [null, 20, 21, true],
            'no build header against an open start' => [null, 20, null, true],
        ];
    }

    #[DataProvider('builds')]
    public function test_a_build_range_needs_the_platform_and_a_build_inside_it(
        ?int $min,
        ?int $max,
        ?int $build,
        bool $on,
    ): void {
        $this->store([
            'state' => RemoteSwitchState::OFF_FOR_PLATFORMS,
            'platforms' => ['ios'],
            'min_build' => $min,
            'max_build' => $max,
        ]);

        $this->assertSame($on, $this->isOn(new ClientContext(ClientPlatform::IOS, $build)));
        $this->assertTrue($this->isOn(new ClientContext(ClientPlatform::ANDROID, $build)));
        $this->assertTrue($this->isOn(new ClientContext(null, $build)));
    }

    public function test_the_message_follows_the_locale_then_the_default_locale_then_is_null(): void
    {
        config(['magic-starter.defaults.locale' => 'en']);
        $switch = $this->store([
            'state' => RemoteSwitchState::OFF,
            'reason' => ['en' => 'Back soon.', 'tr' => 'Yakında geri dönecek.'],
        ]);

        $this->app->setLocale('tr');
        $this->assertSame('Yakında geri dönecek.', $this->switches()->off('photo_upload', null)?->message);

        $this->app->setLocale('de');
        $this->assertSame('Back soon.', $this->switches()->off('photo_upload', null)?->message);

        $switch->update(['reason' => null]);
        $this->assertNull($this->switches()->off('photo_upload', null)?->message);
    }

    public function test_off_for_answers_key_and_message_in_the_current_locale(): void
    {
        $this->store([
            'state' => RemoteSwitchState::OFF,
            'reason' => ['en' => 'Back soon.', 'tr' => 'Yakında geri dönecek.'],
        ]);
        $this->store(['key' => 'comments', 'state' => RemoteSwitchState::OFF]);
        $this->app->setLocale('tr');

        $this->assertSame([
            ['key' => 'photo_upload', 'message' => 'Yakında geri dönecek.'],
            ['key' => 'comments', 'message' => null],
        ], $this->switches()->offFor(null));
    }

    public function test_off_for_lists_only_what_is_off_for_the_caller(): void
    {
        $this->store(['state' => RemoteSwitchState::OFF_FOR_PLATFORMS, 'platforms' => ['ios']]);
        $this->store(['key' => 'comments', 'state' => RemoteSwitchState::OFF]);

        $this->assertSame(['photo_upload', 'comments'], $this->keys(new ClientContext(ClientPlatform::IOS, 1)));
        $this->assertSame(['comments'], $this->keys(null));
    }

    public function test_an_orphaned_key_is_never_applied(): void
    {
        $this->store(['key' => 'retired', 'state' => RemoteSwitchState::OFF]);

        $this->assertSame([], $this->keys(null));

        $this->expectException(InvalidArgumentException::class);
        $this->switches()->isOn('retired', null);
    }

    public function test_every_switch_is_read_in_one_query_through_the_shared_cache(): void
    {
        $this->store(['state' => RemoteSwitchState::OFF]);
        DB::enableQueryLog();

        $this->assertFalse($this->isOn(null));
        $this->assertTrue($this->switches()->isOn('comments', null));

        $this->assertCount(1, DB::getQueryLog());
        $this->assertTrue(Cache::has(RemoteSwitch::CACHE_KEY));
    }

    public function test_a_save_is_visible_to_the_next_read(): void
    {
        $switch = $this->store(['state' => RemoteSwitchState::OFF]);
        $this->assertFalse($this->isOn(null));

        $switch->update(['state' => RemoteSwitchState::ON]);

        $this->assertTrue($this->isOn(null));
    }

    /**
     * A forget before the commit lets a reader cache the old rows again just after it.
     */
    public function test_the_cache_is_forgotten_only_once_the_write_commits(): void
    {
        $switch = $this->store(['state' => RemoteSwitchState::OFF]);
        $this->isOn(null);

        DB::transaction(function () use ($switch): void {
            $switch->update(['state' => RemoteSwitchState::ON]);

            $this->assertTrue(Cache::has(RemoteSwitch::CACHE_KEY));
        });

        $this->assertFalse(Cache::has(RemoteSwitch::CACHE_KEY));
    }

    public function test_a_missing_table_answers_each_registered_default_and_warns_once(): void
    {
        Schema::drop('remote_switches');
        Log::spy();

        $this->assertFalse($this->isOn(null));
        $this->assertTrue($this->switches()->isOn('comments', null));
        $this->assertSame([['key' => 'photo_upload', 'message' => null]], $this->switches()->offFor(null));

        Log::shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'remote_switches_unreadable',
        );
    }

    public function test_a_cache_store_that_is_down_answers_each_registered_default(): void
    {
        Log::spy();
        Cache::shouldReceive('get')->andThrow(new RuntimeException('Cache store down.'));

        $this->assertFalse($this->isOn(null));
        $this->assertTrue($this->switches()->isOn('comments', null));
        Log::shouldHaveReceived('warning')->once();
    }

    /**
     * On PostgreSQL a failed statement aborts the open transaction, so the read runs in a savepoint.
     */
    public function test_a_failed_read_leaves_the_hosts_transaction_usable(): void
    {
        Schema::drop('remote_switches');
        Log::spy();
        $savepoints = 0;
        $this->app['events']->listen(TransactionBeginning::class, function () use (&$savepoints): void {
            $savepoints++;
        });

        DB::transaction(function () use (&$savepoints): void {
            $before = $savepoints;

            $this->assertFalse($this->isOn(null));

            $this->assertSame($before + 1, $savepoints);
            $this->assertSame(1, DB::transactionLevel());
            $this->assertSame(1, DB::selectOne('select 1 as one')->one);
        });
    }

    /**
     * The database cache store queries on the host's connection, so inside its transaction a failed
     * cache statement would abort it, and rows of a save that rolls back would stay cached.
     */
    public function test_inside_a_transaction_the_rows_are_read_and_the_cache_is_left_alone(): void
    {
        $switch = $this->store(['state' => RemoteSwitchState::ON]);
        $this->assertTrue($this->isOn(null));

        DB::beginTransaction();
        $switch->update(['state' => RemoteSwitchState::OFF]);
        $this->assertFalse($this->isOn(null));
        DB::rollBack();

        $this->assertTrue($this->isOn(null));
    }

    public function test_inside_a_transaction_nothing_is_cached(): void
    {
        DB::transaction(fn () => $this->assertTrue($this->isOn(null)));

        $this->assertFalse(Cache::has(RemoteSwitch::CACHE_KEY));
    }

    public function test_a_row_with_an_unknown_state_answers_its_own_default_and_no_other(): void
    {
        $this->store(['state' => RemoteSwitchState::ON]);
        $this->store(['key' => 'comments', 'state' => RemoteSwitchState::OFF]);
        DB::table('remote_switches')->where('key', 'photo_upload')->update(['state' => 'paused']);
        Log::spy();

        // Judged the same from the rows and from the cache.
        foreach (['rows', 'cache'] as $source) {
            $this->assertFalse($this->isOn(null), $source);
            $this->assertFalse($this->switches()->isOn('comments', null), $source);
        }

        DB::table('remote_switches')->where('key', 'comments')->update(['state' => 'paused']);
        Cache::forget(RemoteSwitch::CACHE_KEY);
        $this->assertTrue($this->switches()->isOn('comments', null));

        Log::shouldHaveReceived('warning')->once();
    }

    public function test_an_orphaned_row_is_not_read(): void
    {
        $this->store(['key' => 'retired', 'state' => RemoteSwitchState::OFF]);
        $this->isOn(null);

        $this->assertSame(['photo_upload', 'comments'], array_keys(Cache::get(RemoteSwitch::CACHE_KEY)));
    }

    /**
     * A deploy that registers one more key meets the map the previous release cached.
     */
    public function test_a_key_the_cached_map_does_not_know_is_read(): void
    {
        $this->store(['key' => 'exports', 'state' => RemoteSwitchState::OFF]);
        $this->isOn(null);

        $this->app->make(RemoteSwitchRegistry::class)->define('exports', 'Exports', false);

        $this->assertFalse($this->switches()->isOn('exports', null));
    }

    public function test_with_the_feature_off_every_switch_is_on_and_nothing_is_read(): void
    {
        $this->store(['state' => RemoteSwitchState::OFF]);
        config(['magic-starter.features' => []]);
        DB::enableQueryLog();

        $this->assertTrue($this->isOn(null));
        $this->assertSame([], $this->switches()->offFor(null));
        $this->assertSame([], DB::getQueryLog());
    }

    /**
     * @return list<string>
     */
    private function keys(?ClientContext $client): array
    {
        return array_column($this->switches()->offFor($client), 'key');
    }

    private function isOn(?ClientContext $client): bool
    {
        return $this->switches()->isOn('photo_upload', $client);
    }

    private function switches(): RemoteSwitches
    {
        return $this->app->make(RemoteSwitches::class);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function store(array $attributes): RemoteSwitch
    {
        return RemoteSwitch::query()->create(['key' => 'photo_upload', ...$attributes]);
    }
}
