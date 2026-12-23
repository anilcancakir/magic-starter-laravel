<?php

namespace AnilcanCakir\MagicStarter\Tests\Database;

use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Locks the push devices stub to the shape the report endpoint writes.
 *
 * The stub is `hasTable` guarded, so an application that already built this
 * table (uptizm did, before the package owned it) keeps its own shape. That is
 * why the fresh shape has to be the same one: a guard that skips makes the
 * first shape the permanent one.
 */
class PushDevicesMigrationTest extends TestCase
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
    public function test_it_creates_the_table_with_its_columns_and_indexes(bool $useUuids): void
    {
        config()->set('magic-starter.use_uuids', $useUuids);
        $this->migrate('create_users_table.php');

        $this->migrate('create_push_devices_table.php');

        $this->assertTrue(Schema::hasColumns('push_devices', [
            'id',
            'user_id',
            'external_id',
            'subscription_id',
            'reachability',
            'captured_at',
            'reported_at',
            'created_at',
            'updated_at',
        ]));
        $this->assertTrue(Schema::hasIndex('push_devices', [
            'user_id',
            'subscription_id',
        ], 'unique'));
        $this->assertTrue(Schema::hasIndex('push_devices', [
            'user_id',
            'reported_at',
        ]));
    }

    public function test_it_is_a_no_op_when_the_table_already_exists(): void
    {
        Schema::create('push_devices', function (Blueprint $table): void {
            $table->id();
            $table->string('legacy_column');
        });

        $this->migrate('create_push_devices_table.php');

        $this->assertTrue(Schema::hasColumn('push_devices', 'legacy_column'));
        $this->assertFalse(Schema::hasColumn('push_devices', 'reachability'));
    }

    /**
     * An installed table gains the tie to a token: its rows stay, untied, and a tied row goes with its token.
     */
    #[DataProvider('keyModes')]
    public function test_the_token_column_joins_an_existing_table_and_keeps_its_rows(bool $useUuids): void
    {
        config()->set('magic-starter.use_uuids', $useUuids);
        // Testbench turns SQLite's foreign keys off; an application has them on.
        Schema::enableForeignKeyConstraints();
        $this->migrate('create_users_table.php');
        $this->migrate('create_personal_access_tokens_table.php');
        $this->migrate('create_push_devices_table.php');
        $userId = $useUuids ? (string) Str::uuid() : 1;
        $tokenId = $useUuids ? (string) Str::uuid() : 1;
        DB::table('users')->insert([
            'id' => $userId,
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'password' => 'hash',
        ]);
        DB::table('personal_access_tokens')->insert([
            'id' => $tokenId,
            'tokenable_type' => 'user',
            'tokenable_id' => $userId,
            'name' => 'phone',
            'token' => 'hash',
        ]);
        $device = fn (int $number): array => [
            'id' => $useUuids ? (string) Str::uuid() : $number,
            'user_id' => $userId,
            'subscription_id' => "sub-{$number}",
            'reachability' => 'on',
            'captured_at' => now(),
            'reported_at' => now(),
        ];
        DB::table('push_devices')->insert($device(1));

        $this->migrate('add_personal_access_token_id_to_push_devices_table.php');

        $this->assertNull(DB::table('push_devices')->sole()->personal_access_token_id);
        $this->assertTrue(Schema::hasIndex('push_devices', ['user_id', 'subscription_id'], 'unique'));
        DB::table('push_devices')->insert([...$device(2), 'personal_access_token_id' => $tokenId]);
        DB::table('personal_access_tokens')->delete();
        $this->assertSame(['sub-1'], DB::table('push_devices')->pluck('subscription_id')->all());
    }

    public function test_the_token_column_can_be_added_twice_and_taken_back(): void
    {
        $this->migrate('create_users_table.php');
        $this->migrate('create_personal_access_tokens_table.php');
        $this->migrate('create_push_devices_table.php');
        $migration = require __DIR__ . '/../../database/migrations/add_personal_access_token_id_to_push_devices_table.php';

        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasColumn('push_devices', 'personal_access_token_id'));

        $migration->down();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('push_devices', 'personal_access_token_id'));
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
