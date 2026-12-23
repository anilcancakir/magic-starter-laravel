<?php

use AnilcanCakir\MagicStarter\Support\MigrationHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Minimum supported builds: one row per platform whose minimum staff set from
 * the admin panel.
 *
 * A row wins over `magic-starter.releases.minimum_build`, a null `build` as "no
 * minimum"; a platform without a row follows the config value.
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
        if (Schema::hasTable('release_minimum_builds')) {
            return;
        }

        Schema::create('release_minimum_builds', function (Blueprint $table): void {
            MigrationHelper::primaryKey($table);

            $table->string('platform', 16)->unique();
            $table->unsignedInteger('build')->nullable();

            MigrationHelper::foreignKey($table, 'updated_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('release_minimum_builds');
    }
};
