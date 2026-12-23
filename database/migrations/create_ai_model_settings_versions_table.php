<?php

use AnilcanCakir\MagicStarter\Support\MigrationHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI model settings versions: one row per change staff made to a task's model
 * settings, a save, a restore or a return to the code defaults.
 *
 * `version` counts from 1 within one `key`, and `restored_version` is the
 * number a restore brought back. `settings_hash` is the hash an AI run records,
 * so a run can be matched to the change it ran under. A null `model` is a
 * return to the code defaults.
 *
 * The table is a history. `key` carries no foreign key, and `changed_by` is
 * nulled when the staff user is deleted.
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
        if (Schema::hasTable('ai_model_settings_versions')) {
            return;
        }

        Schema::create('ai_model_settings_versions', function (Blueprint $table): void {
            MigrationHelper::primaryKey($table);

            $table->string('key', 100);
            $table->unsignedInteger('version');
            $table->string('change', 16);
            $table->string('model', 128)->nullable();
            $table->string('fallback', 128)->nullable();
            $table->unsignedInteger('max_tokens')->nullable();
            $table->decimal('temperature', 3, 2)->nullable();
            $table->char('settings_hash', 64)->nullable();
            $table->unsignedInteger('restored_version')->nullable();

            MigrationHelper::foreignKey($table, 'changed_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();

            $table->unique([
                'key',
                'version',
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_model_settings_versions');
    }
};
