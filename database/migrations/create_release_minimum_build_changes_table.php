<?php

use AnilcanCakir\MagicStarter\Support\MigrationHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * History of the minimum supported builds: one appended row per change, with who
 * made it and the value before and after.
 *
 * Kept whether or not the `audit` feature is on. A deleted user leaves the row
 * with an empty `changed_by`.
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
        if (Schema::hasTable('release_minimum_build_changes')) {
            return;
        }

        Schema::create('release_minimum_build_changes', function (Blueprint $table): void {
            MigrationHelper::primaryKey($table);

            $table->string('platform', 16);
            $table->unsignedInteger('old')->nullable();
            $table->unsignedInteger('new')->nullable();

            MigrationHelper::foreignKey($table, 'changed_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('created_at')->nullable()->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('release_minimum_build_changes');
    }
};
