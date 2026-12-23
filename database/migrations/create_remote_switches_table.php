<?php

use AnilcanCakir\MagicStarter\Support\MigrationHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remote switches: one row per registered capability staff have turned off at least once.
 *
 * `key` is the host's own name for the capability and is unique; a key without a row is on.
 * `state` is `on`, `off` (every caller) or `off_for_platforms`, and only the last one uses
 * `platforms` (a JSON list) and the optional build range, whose ends are both inclusive. `reason`
 * is a JSON map of locale to the text shown to the person.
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
        if (Schema::hasTable('remote_switches')) {
            return;
        }

        Schema::create('remote_switches', function (Blueprint $table): void {
            MigrationHelper::primaryKey($table);

            $table->string('key', 100)->unique();
            $table->string('state', 32);
            $table->json('platforms')->nullable();
            $table->unsignedInteger('min_build')->nullable();
            $table->unsignedInteger('max_build')->nullable();
            $table->json('reason')->nullable();

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('remote_switches');
    }
};
