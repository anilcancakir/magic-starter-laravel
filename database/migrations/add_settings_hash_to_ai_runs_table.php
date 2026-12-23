<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The hash of the model settings a run was made with, beside its `prompt_hash`,
 * so a change in output can be tied to a change of settings.
 *
 * Additive only: the column is nullable and no existing row is read or
 * rewritten. An application that has not run it keeps recording runs without
 * the hash. It carries no index: nothing filters runs by the hash, and building
 * one blocks inserts on a large table. Guarded by `hasColumn`, so a second run
 * is a no-op.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasColumn('ai_runs', 'settings_hash')) {
            return;
        }

        Schema::table('ai_runs', function (Blueprint $table): void {
            $table->char('settings_hash', 64)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasColumn('ai_runs', 'settings_hash')) {
            return;
        }

        Schema::table('ai_runs', function (Blueprint $table): void {
            $table->dropColumn('settings_hash');
        });
    }
};
