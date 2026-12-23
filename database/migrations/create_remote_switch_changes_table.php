<?php

use AnilcanCakir\MagicStarter\Support\MigrationHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remote switch history: one row per change staff made, with the state before and after.
 *
 * `key` names the switch and carries no foreign key, so the history stays readable whatever
 * happens to the row it describes. `changed_by` is a nullable foreign key with `nullOnDelete()`:
 * deleting the staff account clears the pointer and keeps the row.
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
        if (Schema::hasTable('remote_switch_changes')) {
            return;
        }

        Schema::create('remote_switch_changes', function (Blueprint $table): void {
            MigrationHelper::primaryKey($table);

            $table->string('key', 100);

            MigrationHelper::foreignKey($table, 'changed_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->json('old_state');
            $table->json('new_state');
            $table->timestamp('created_at')->nullable();

            // The history of one switch, newest first.
            $table->index([
                'key',
                'created_at',
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('remote_switch_changes');
    }
};
