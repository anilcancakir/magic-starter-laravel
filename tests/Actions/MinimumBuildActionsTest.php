<?php

namespace AnilcanCakir\MagicStarter\Tests\Actions;

use AnilcanCakir\MagicStarter\Actions\UpdateMinimumBuilds;
use AnilcanCakir\MagicStarter\Contracts\UpdatesMinimumBuilds;
use AnilcanCakir\MagicStarter\Enums\ReleasePlatform;
use AnilcanCakir\MagicStarter\Enums\ReleaseStatus;
use AnilcanCakir\MagicStarter\Models\AppRelease;
use AnilcanCakir\MagicStarter\Models\ReleaseMinimumBuild;
use AnilcanCakir\MagicStarter\Models\ReleaseMinimumBuildChange;
use AnilcanCakir\MagicStarter\Support\ReleaseFeed;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteUser;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Locks the contract staff set the minimum supported builds through: what it refuses,
 * what it stores and the history each change leaves.
 */
class MinimumBuildActionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'create_users_table.php',
            'create_app_releases_table.php',
            'create_release_minimum_builds_table.php',
            'create_release_minimum_build_changes_table.php',
        ] as $migration) {
            $this->artisan('migrate', [
                '--path' => __DIR__ . '/../../database/migrations/' . $migration,
                '--realpath' => true,
            ]);
        }

        $this->publishRelease('1.0.0', iosBuild: 100, androidBuild: 200);
    }

    public function test_the_contract_resolves_to_the_default_action(): void
    {
        $this->assertInstanceOf(UpdateMinimumBuilds::class, app(UpdatesMinimumBuilds::class));
    }

    /**
     * @return array<string, array{int}>
     */
    public static function acceptedMinimums(): array
    {
        return [
            'below the latest build' => [99],
            'equal to the latest build' => [100],
        ];
    }

    #[DataProvider('acceptedMinimums')]
    public function test_a_minimum_up_to_the_latest_published_build_is_stored(int $build): void
    {
        app(UpdatesMinimumBuilds::class)->update($this->staff(), ['ios' => $build]);

        $this->assertSame($build, ReleaseFeed::minimumBuilds()['ios']);
    }

    public function test_a_minimum_above_the_latest_published_build_is_refused_without_writing(): void
    {
        $this->assertRefused(['ios' => 101, 'android' => 150], 'ios');

        $this->assertSame(0, ReleaseMinimumBuild::query()->count());
        $this->assertSame(0, ReleaseMinimumBuildChange::query()->count());
    }

    public function test_each_platform_is_bounded_by_its_own_latest_build(): void
    {
        app(UpdatesMinimumBuilds::class)->update($this->staff(), ['android' => 200]);

        $this->assertRefused(['android' => 201], 'android');
    }

    public function test_a_draft_release_does_not_raise_the_bound(): void
    {
        $this->publishRelease('2.0.0', iosBuild: 500, androidBuild: 500, status: ReleaseStatus::DRAFT);

        $this->assertRefused(['ios' => 101], 'ios');
    }

    public function test_a_minimum_is_refused_for_a_platform_with_no_published_build(): void
    {
        AppRelease::query()->delete();

        $this->assertRefused(['ios' => 1], 'ios');
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidMinimums(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
            'text' => ['abc'],
            'float' => [1.5],
            'above the column bound' => [2147483648],
        ];
    }

    #[DataProvider('invalidMinimums')]
    public function test_a_value_that_is_not_a_build_number_is_refused(mixed $value): void
    {
        $this->assertRefused(['ios' => $value], 'ios');
    }

    public function test_the_first_change_records_the_user_and_the_value_clients_read_before(): void
    {
        config(['magic-starter.releases.minimum_build.ios' => 50]);
        $staff = $this->staff();

        app(UpdatesMinimumBuilds::class)->update($staff, ['ios' => 90]);

        $change = ReleaseMinimumBuildChange::query()->sole();

        $this->assertSame(ReleasePlatform::IOS, $change->platform);
        $this->assertSame(50, $change->old);
        $this->assertSame(90, $change->new);
        $this->assertSame($staff->getKey(), $change->changed_by);
        $this->assertNotNull($change->created_at);
        $this->assertSame($staff->getKey(), ReleaseMinimumBuild::query()->sole()->updated_by);
    }

    public function test_a_later_change_adds_a_row_and_keeps_one_stored_value_per_platform(): void
    {
        app(UpdatesMinimumBuilds::class)->update($this->staff(), ['ios' => 80]);
        app(UpdatesMinimumBuilds::class)->update($this->staff(), ['ios' => null]);

        $this->assertSame(1, ReleaseMinimumBuild::query()->count());
        $this->assertNull(ReleaseMinimumBuild::query()->sole()->build);
        $this->assertSame(
            [[null, 80], [80, null]],
            ReleaseMinimumBuildChange::query()
                ->get()
                ->map(static fn (ReleaseMinimumBuildChange $change): array => [$change->old, $change->new])
                ->sortBy(static fn (array $pair): int => $pair[1] === null ? 1 : 0)
                ->values()
                ->all(),
        );
    }

    public function test_clearing_a_configured_minimum_stores_no_minimum(): void
    {
        config(['magic-starter.releases.minimum_build.ios' => 50]);

        app(UpdatesMinimumBuilds::class)->update($this->staff(), ['ios' => null]);

        $this->assertNull(ReleaseFeed::minimumBuilds()['ios']);
    }

    public function test_a_value_clients_already_read_writes_nothing(): void
    {
        config(['magic-starter.releases.minimum_build.ios' => 50]);

        app(UpdatesMinimumBuilds::class)->update($this->staff(), ['ios' => '50', 'android' => '']);

        $this->assertSame(0, ReleaseMinimumBuild::query()->count());
        $this->assertSame(0, ReleaseMinimumBuildChange::query()->count());
    }

    public function test_a_platform_left_out_of_the_input_is_not_touched(): void
    {
        app(UpdatesMinimumBuilds::class)->update($this->staff(), ['android' => 150]);
        app(UpdatesMinimumBuilds::class)->update($this->staff(), ['ios' => 90]);

        $this->assertSame(['ios' => 90, 'android' => 150], ReleaseFeed::minimumBuilds());
        $this->assertSame(2, ReleaseMinimumBuildChange::query()->count());
    }

    public function test_an_untouched_value_above_a_withdrawn_build_does_not_block_the_other_platform(): void
    {
        app(UpdatesMinimumBuilds::class)->update($this->staff(), ['ios' => 100]);
        AppRelease::query()->update(['ios_build' => 60]);

        app(UpdatesMinimumBuilds::class)->update($this->staff(), ['ios' => 100, 'android' => 150]);

        $this->assertSame(['ios' => 100, 'android' => 150], ReleaseFeed::minimumBuilds());
    }

    public function test_the_stored_minimums_are_read_and_written_under_one_cache_lock(): void
    {
        $lock = static fn () => Cache::lock('magic-starter.minimum-builds.lock', 10);
        $held = [];

        DB::listen(static function (QueryExecuted $query) use ($lock, &$held): void {
            if (! str_contains($query->sql, 'release_minimum_build')) {
                return;
            }

            $probe = $lock();
            $acquired = $probe->get();
            $held[] = ! $acquired;

            if ($acquired) {
                $probe->release();
            }
        });

        app(UpdatesMinimumBuilds::class)->update($this->staff(), ['ios' => 90]);

        $this->assertNotEmpty($held);
        $this->assertNotContains(false, $held);
        $this->assertTrue($lock()->get(), 'The lock outlived the save.');
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function assertRefused(array $input, string $key): void
    {
        try {
            app(UpdatesMinimumBuilds::class)->update($this->staff(), $input);
            $this->fail('The input was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($key, $exception->errors());
        }
    }

    private function staff(): ConcreteUser
    {
        return ConcreteUser::query()->firstOrCreate(['email' => 'staff@example.com'], [
            'name' => 'Staff',
            'password' => 'secret',
        ]);
    }

    private function publishRelease(
        string $version,
        ?int $iosBuild = null,
        ?int $androidBuild = null,
        ReleaseStatus $status = ReleaseStatus::PUBLISHED,
    ): void {
        AppRelease::query()->create([
            'version' => $version,
            'status' => $status,
            'published_at' => now()->subDay(),
            'ios_build' => $iosBuild,
            'android_build' => $androidBuild,
            'items' => [['type' => 'new', 'text' => ['en' => 'Something']]],
        ]);
    }
}
