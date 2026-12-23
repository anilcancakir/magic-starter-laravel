<?php

namespace AnilcanCakir\MagicStarter\Tests\Database;

use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Locks the minimum build stubs to the shape the feed and the history read and write.
 */
class ReleaseMinimumBuildsMigrationTest extends TestCase
{
    /**
     * @return array<string, array{bool}>
     */
    public static function keyModes(): array
    {
        return [
            'uuid keys' => [
                true,
            ],
            'integer keys' => [
                false,
            ],
        ];
    }

    #[DataProvider('keyModes')]
    public function test_it_creates_both_tables_with_their_columns(bool $useUuids): void
    {
        config()->set('magic-starter.use_uuids', $useUuids);

        $this->migrate('create_users_table.php');
        $this->migrate('create_release_minimum_builds_table.php');
        $this->migrate('create_release_minimum_build_changes_table.php');

        $this->assertTrue(Schema::hasColumns('release_minimum_builds', [
            'id',
            'platform',
            'build',
            'updated_by',
            'created_at',
            'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumns('release_minimum_build_changes', [
            'id',
            'platform',
            'old',
            'new',
            'changed_by',
            'created_at',
        ]));
        $this->assertFalse(Schema::hasColumn('release_minimum_build_changes', 'updated_at'));
        $this->assertTrue(Schema::hasIndex('release_minimum_builds', ['platform'], 'unique'));
    }

    public function test_it_refuses_a_second_row_for_the_same_platform(): void
    {
        $this->migrate('create_users_table.php');
        $this->migrate('create_release_minimum_builds_table.php');

        $row = static fn (): array => ['id' => (string) Str::uuid(), 'platform' => 'ios'];

        DB::table('release_minimum_builds')->insert($row());

        $this->expectException(UniqueConstraintViolationException::class);

        DB::table('release_minimum_builds')->insert($row());
    }

    public function test_a_second_run_is_a_no_op(): void
    {
        $this->migrate('create_users_table.php');

        foreach (['builds', 'build_changes'] as $table) {
            $migration = require __DIR__ . "/../../database/migrations/create_release_minimum_{$table}_table.php";

            $migration->up();
            $migration->up();

            $this->assertTrue(Schema::hasTable("release_minimum_{$table}"));
        }
    }

    /**
     * Run one of the package's migration stubs by file name.
     */
    private function migrate(string $file): void
    {
        $this->artisan('migrate', [
            '--path' => __DIR__ . '/../../database/migrations/' . $file,
            '--realpath' => true,
        ]);
    }
}
