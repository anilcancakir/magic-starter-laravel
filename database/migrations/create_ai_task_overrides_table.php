<?php

use AnilcanCakir\MagicStarter\Support\MigrationHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI task overrides: one row per registered AI task whose limits or schedule staff changed from the admin
 * panel, or which the scheduler has started.
 *
 * `key` is the host's own task name and is unique. A null limit or `schedule` is one staff left alone, so the
 * code default answers; a `schedule` of `off` is one they turned off. `version` counts the saves of staff and
 * guards against a save from an older one. `schedule_saved_at` and `last_due_at` are Unix timestamps, so the
 * scheduler compares instants whatever the application's timezone.
 *
 * Guarded by `hasTable`: this migration creates a table it owns outright, so a second run is a plain no-op.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('ai_task_overrides')) {
            return;
        }

        Schema::create('ai_task_overrides', function (Blueprint $table): void {
            MigrationHelper::primaryKey($table);

            $table->string('key', 100)->unique();
            $table->unsignedInteger('version')->default(0);
            $table->unsignedInteger('max_steps')->nullable();
            $table->unsignedInteger('max_tokens')->nullable();
            $table->decimal('max_run_cost_usd', 18, 8)->nullable();
            $table->decimal('max_day_cost_usd', 18, 8)->nullable();
            $table->string('schedule', 64)->nullable();
            $table->unsignedBigInteger('schedule_saved_at')->nullable();
            $table->unsignedBigInteger('last_due_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_task_overrides');
    }
};
