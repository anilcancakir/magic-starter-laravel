<?php

namespace AnilcanCakir\MagicStarter\Tests\Database;

use AnilcanCakir\MagicStarter\Support\MigrationHelper;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Locks the announcements stub to the shape the feed and the panel read.
 */
class AnnouncementsMigrationTest extends TestCase
{
    /**
     * @return array<string, array{bool}>
     */
    public static function keyModes(): array
    {
        return [
            'uuid keys' => [true],
            'integer keys' => [false],
        ];
    }

    #[DataProvider('keyModes')]
    public function test_it_creates_the_table_in_both_key_modes_and_drops_it(bool $useUuids): void
    {
        config()->set('magic-starter.use_uuids', $useUuids);
        Schema::create('users', static function (Blueprint $table): void {
            MigrationHelper::primaryKey($table);
        });
        $migration = require __DIR__ . '/../../database/migrations/create_announcements_table.php';

        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasColumns('announcements', [
            'id',
            'title',
            'body',
            'severity',
            'audience',
            'platforms',
            'dismissible',
            'starts_at',
            'ends_at',
            'created_by',
            'updated_by',
            'created_at',
            'updated_at',
            'deleted_at',
        ]));
        $this->assertTrue(Schema::hasIndex('announcements', ['ends_at', 'starts_at']));

        $migration->down();

        $this->assertFalse(Schema::hasTable('announcements'));
    }

    #[DataProvider('keyModes')]
    public function test_it_creates_the_history_in_both_key_modes_and_drops_it(bool $useUuids): void
    {
        config()->set('magic-starter.use_uuids', $useUuids);
        Schema::create('users', static function (Blueprint $table): void {
            MigrationHelper::primaryKey($table);
        });
        $migration = require __DIR__ . '/../../database/migrations/create_announcement_changes_table.php';

        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasColumns('announcement_changes', [
            'id',
            'announcement_id',
            'changed_by',
            'old_state',
            'new_state',
            'created_at',
        ]));
        $this->assertTrue(Schema::hasIndex('announcement_changes', ['announcement_id', 'created_at']));

        $migration->down();

        $this->assertFalse(Schema::hasTable('announcement_changes'));
    }
}
