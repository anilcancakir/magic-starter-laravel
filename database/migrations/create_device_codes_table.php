<?php

use AnilcanCakir\MagicStarter\Support\MigrationHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Device codes table: one row per device-code sign-in (RFC 8628), from the device's request through the person's
 * decision to the single token mint.
 *
 * The device code is kept only as its sha256 hex (`device_code_hash`); `user_code` is stored normalised (at most eight
 * characters, no hyphen). `user_id` is the approving user and stays null until a decision. The `issue_*` columns
 * describe the request that started it, so the approving person can tell whether it is their own screen.
 *
 * Guarded by `hasTable`, so an application that built this table itself keeps its shape.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('device_codes')) {
            return;
        }

        Schema::create('device_codes', function (Blueprint $table): void {
            MigrationHelper::primaryKey($table);
            $table->string('user_code', 8)->unique();
            $table->char('device_code_hash', 64)->unique();
            $table->string('status', 16)->default('pending');
            MigrationHelper::foreignKey($table, 'user_id')
                ->nullable()
                ->constrained('users')
                ->cascadeOnDelete();
            $table->unsignedSmallInteger('interval');
            $table->timestamp('last_polled_at')->nullable();
            $table->string('issue_ip', 45)->nullable();
            $table->text('issue_user_agent')->nullable();
            $table->char('issue_country', 2)->nullable();
            $table->string('reported_name', 60)->nullable();
            // The prune reads it.
            $table->timestamp('expires_at')->index();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('consumed_at')->nullable();

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('device_codes');
    }
};
