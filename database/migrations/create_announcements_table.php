<?php

use AnilcanCakir\MagicStarter\Support\MigrationHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Announcements: a notice staff show the app's users for a while.
 *
 * Global to the app, not to a team, so there is no `team_id`. A notice is live
 * while `starts_at <= now < ends_at`, both in UTC. They are `dateTime` columns
 * because MySQL converts a `timestamp` with the session's timezone and refuses
 * one past 2038. `title` and `body` are locale => plain text maps. `audience` is
 * `everyone`, `guests`, `signed_in` or a key of the host's own; `platforms` is a
 * list of `ios`, `android` and `web`, null for all of them.
 *
 * `created_by` and `updated_by` are nulled when their user is deleted, so the
 * notice outlives its author, and a withdrawn notice stays as a soft delete.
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
        if (Schema::hasTable('announcements')) {
            return;
        }

        Schema::create('announcements', function (Blueprint $table): void {
            MigrationHelper::primaryKey($table);

            $table->json('title');
            $table->json('body');
            $table->string('severity', 16);
            $table->string('audience', 64);
            $table->json('platforms')->nullable();
            $table->boolean('dismissible')->default(true);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');

            MigrationHelper::foreignKey($table, 'created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            MigrationHelper::foreignKey($table, 'updated_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();
            $table->softDeletes();

            // The end first: past notices pile up, and few rows are still to end.
            $table->index([
                'ends_at',
                'starts_at',
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('announcements');
    }
};
