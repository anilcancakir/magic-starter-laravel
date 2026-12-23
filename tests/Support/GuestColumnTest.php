<?php

namespace AnilcanCakir\MagicStarter\Tests\Support;

use AnilcanCakir\MagicStarter\Support\GuestColumn;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Whose answer the cached look at the guest column is, and when a migration makes it stale.
 */
class GuestColumnTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->boolean('is_guest')->default(false);
        });
    }

    public function test_another_database_on_the_same_connection_gets_its_own_answer(): void
    {
        $this->assertTrue(GuestColumn::exists());

        $connection = DB::connection();
        $first = $connection->getDatabaseName();
        $connection->setDatabaseName('another');
        Schema::table('users', static fn (Blueprint $table) => $table->dropColumn('is_guest'));

        $this->assertFalse(GuestColumn::exists());

        $connection->setDatabaseName($first);

        $this->assertTrue(GuestColumn::exists(), 'the first database kept the answer it was given');
    }

    public function test_another_schema_of_the_same_database_gets_its_own_answer(): void
    {
        $this->assertTrue(GuestColumn::exists());

        $name = DB::getDefaultConnection();
        $pdo = DB::connection()->getPdo();
        config()->set("database.connections.{$name}.search_path", ['tenant_b', 'public']);
        DB::purge($name);
        DB::connection()->setPdo($pdo);
        Schema::table('users', static fn (Blueprint $table) => $table->dropColumn('is_guest'));

        $this->assertFalse(GuestColumn::exists());
    }

    public function test_another_table_prefix_gets_its_own_answer(): void
    {
        $this->assertTrue(GuestColumn::exists());

        DB::connection()->setTablePrefix('other_');
        Schema::create('users', static fn (Blueprint $table) => $table->uuid('id')->primary());

        $this->assertFalse(GuestColumn::exists());
    }

    public function test_a_cache_that_cannot_be_reached_is_reported_and_the_schema_is_asked_instead(): void
    {
        Exceptions::fake();
        Cache::shouldReceive('remember')->twice()->andThrow(new RuntimeException('connection refused'));

        $this->assertTrue(GuestColumn::exists());

        Schema::table('users', static fn (Blueprint $table) => $table->dropColumn('is_guest'));

        $this->assertFalse(GuestColumn::exists());
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_a_finished_migration_drops_the_answer(): void
    {
        $this->assertTrue(GuestColumn::exists());
        Schema::table('users', static fn (Blueprint $table) => $table->dropColumn('is_guest'));
        $this->assertTrue(GuestColumn::exists(), 'the answer is cached until the migration ends');

        event(new MigrationsEnded('down'));

        $this->assertFalse(GuestColumn::exists());
    }

    /**
     * A reset may have dropped the very table a database cache store lives in.
     */
    public function test_a_cache_that_cannot_be_reached_is_reported_and_does_not_fail_the_migration(): void
    {
        Exceptions::fake();
        Cache::shouldReceive('forget')->once()->andThrow(new RuntimeException('no such table: cache'));

        event(new MigrationsEnded('down'));

        Exceptions::assertReported(RuntimeException::class);
    }
}
