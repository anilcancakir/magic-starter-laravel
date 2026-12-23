<?php

use AnilcanCakir\MagicStarter\Support\MigrationHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI model overrides: one row per registered AI task whose model settings staff
 * changed from the admin panel.
 *
 * `key` is the host's own task name (`photo.estimate`) and is unique, so a task
 * has at most one override. A null `model` is a task that was returned to its
 * code defaults; the row stays, because its page is where the versions are read
 * and restored.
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
        if (Schema::hasTable('ai_model_overrides')) {
            return;
        }

        Schema::create('ai_model_overrides', function (Blueprint $table): void {
            MigrationHelper::primaryKey($table);

            $table->string('key', 100)->unique();
            $table->string('model', 128)->nullable();
            $table->string('fallback', 128)->nullable();
            $table->unsignedInteger('max_tokens')->nullable();
            $table->decimal('temperature', 3, 2)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_model_overrides');
    }
};
