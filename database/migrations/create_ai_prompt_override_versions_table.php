<?php

use AnilcanCakir\MagicStarter\Support\MigrationHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI prompt override versions: one row per saved body of a prompt override, so
 * staff can read what a save replaced and put it back. A row is never updated.
 *
 * - `key` carries NO foreign key: deleting an override keeps its versions, and
 *   an override created again under the key finds them.
 * - `saved_by` is a nullable foreign key with `nullOnDelete()`, so a version
 *   outlives its author. It is also null for a body that was saved before this
 *   table existed; such a body gets its row on the first save that replaces it,
 *   and this migration invents none.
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
        if (Schema::hasTable('ai_prompt_override_versions')) {
            return;
        }

        Schema::create('ai_prompt_override_versions', function (Blueprint $table): void {
            MigrationHelper::primaryKey($table);

            $table->string('key', 100);
            $table->longText('body');
            $table->char('default_hash', 64);

            MigrationHelper::foreignKey($table, 'saved_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('created_at')->nullable();

            // The versions of one prompt, newest first.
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
        Schema::dropIfExists('ai_prompt_override_versions');
    }
};
