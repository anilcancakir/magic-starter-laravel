<?php

namespace AnilcanCakir\MagicStarter\Tests\Models;

use AnilcanCakir\MagicStarter\Enums\DeviceCodeStatus;
use AnilcanCakir\MagicStarter\Models\DeviceCode;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteUser;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Locks the device code row: the device code is kept only as its hash and never serialised, both codes are unique,
 * the columns cast, and a row is pruned a day past its expiry and not before.
 */
final class DeviceCodeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->timestamps();
        });

        $this->runMigration();
    }

    public function test_the_migration_creates_every_column_of_the_contract(): void
    {
        $this->assertTrue(Schema::hasColumns('device_codes', [
            'id',
            'user_code',
            'device_code_hash',
            'status',
            'user_id',
            'interval',
            'last_polled_at',
            'issue_ip',
            'issue_user_agent',
            'issue_country',
            'reported_name',
            'expires_at',
            'approved_at',
            'consumed_at',
            'created_at',
            'updated_at',
        ]));
    }

    public function test_the_migration_is_a_no_op_when_the_table_exists(): void
    {
        $this->runMigration();

        $this->assertTrue(Schema::hasTable('device_codes'));
    }

    public function test_a_new_row_is_pending_with_a_uuid_key_and_cast_columns(): void
    {
        $row = $this->makeRow()->fresh();

        $this->assertSame(DeviceCodeStatus::PENDING, $row->status);
        $this->assertSame('pending', $row->getRawOriginal('status'));
        $this->assertTrue(Str::isUuid((string) $row->getKey()));
        $this->assertSame(5, $row->interval);
        $this->assertInstanceOf(Carbon::class, $row->expires_at);
        $this->assertNull($row->approved_at);
        $this->assertNull($row->consumed_at);
        $this->assertNull($row->last_polled_at);
    }

    public function test_the_device_code_hash_never_serialises(): void
    {
        $row = $this->makeRow();

        $this->assertArrayNotHasKey('device_code_hash', $row->toArray());
        $this->assertStringNotContainsString($row->device_code_hash, $row->toJson());
        $this->assertSame('BCDFGHJK', $row->toArray()['user_code']);
    }

    public function test_the_user_code_is_unique(): void
    {
        $this->makeRow(userCode: 'BCDFGHJK', deviceCode: 'first');

        $this->expectException(UniqueConstraintViolationException::class);

        $this->makeRow(userCode: 'BCDFGHJK', deviceCode: 'second');
    }

    public function test_the_device_code_hash_is_unique(): void
    {
        $this->makeRow(userCode: 'BCDFGHJK', deviceCode: 'same');

        $this->expectException(UniqueConstraintViolationException::class);

        $this->makeRow(userCode: 'LMNPQRST', deviceCode: 'same');
    }

    public function test_the_approving_user_is_a_relation(): void
    {
        $user = ConcreteUser::query()->create([
            'name' => 'Jane',
        ]);
        $row = $this->makeRow();
        $row->forceFill([
            'user_id' => $user->getKey(),
            'status' => DeviceCodeStatus::APPROVED,
            'approved_at' => now(),
        ])->save();

        $fresh = $row->fresh();

        $this->assertTrue($fresh->user->is($user));
        $this->assertSame(DeviceCodeStatus::APPROVED, $fresh->status);
        $this->assertSame('approved', $fresh->getRawOriginal('status'));
        $this->assertInstanceOf(Carbon::class, $fresh->approved_at);
    }

    public function test_a_row_is_pruned_one_day_past_its_expiry_and_not_before(): void
    {
        $this->freezeSecond();
        $stale = $this->makeRow(userCode: 'BCDFGHJK', deviceCode: 'stale', expiresAt: now()->subDay()->subSecond());
        $recent = $this->makeRow(userCode: 'LMNPQRST', deviceCode: 'recent', expiresAt: now()->subHours(23));
        $live = $this->makeRow(userCode: 'VWXZBCDF', deviceCode: 'live', expiresAt: now()->addMinutes(10));

        $pruned = (new DeviceCode)->pruneAll();

        $this->assertSame(1, $pruned);
        $this->assertNull(DeviceCode::query()->find($stale->getKey()));
        $this->assertNotNull(DeviceCode::query()->find($recent->getKey()));
        $this->assertNotNull(DeviceCode::query()->find($live->getKey()));
    }

    private function makeRow(
        string $userCode = 'BCDFGHJK',
        string $deviceCode = 'device-code',
        ?Carbon $expiresAt = null,
    ): DeviceCode {
        return DeviceCode::query()->create([
            'user_code' => $userCode,
            'device_code_hash' => hash('sha256', $deviceCode),
            'interval' => 5,
            'issue_ip' => '203.0.113.7',
            'issue_user_agent' => 'Watchools/1.0 (tvOS 18.0)',
            'issue_country' => 'TR',
            'reported_name' => 'Living room',
            'expires_at' => $expiresAt ?? now()->addMinutes(10),
        ]);
    }

    private function runMigration(): void
    {
        $migration = require __DIR__ . '/../../database/migrations/create_device_codes_table.php';
        $migration->up();
    }
}
