<?php

use AnilcanCakir\MagicStarter\Support\MigrationHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Announcement changes: one row per notice staff created, changed or withdrew,
 * with what it said before and after. A row is never updated.
 *
 * - `announcement_id` carries NO foreign key: a notice an application deletes
 *   for good keeps its history.
 * - `changed_by` is a nullable foreign key with `nullOnDelete()`, so a row
 *   outlives the staff account that made the change.
 * - `old_state` is null for a notice that was created and `new_state` for one
 *   that was withdrawn. Notices older than this table get no row here.
 *
 * Guarded by `hasTable`: this migration creates a table it owns outright, so a
 * second run is a plain no-op.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('announcement_changes')) {
            return;
        }

        Schema::create('announcement_changes', function (Blueprint $table): void {
            MigrationHelper::primaryKey($table);
            MigrationHelper::foreignKey($table, 'announcement_id');

            MigrationHelper::foreignKey($table, 'changed_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->json('old_state')->nullable();
            $table->json('new_state')->nullable();
            $table->timestamp('created_at')->nullable();

            // The changes of one announcement, newest first.
            $table->index([
                'announcement_id',
                'created_at',
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('announcement_changes');
    }
};
