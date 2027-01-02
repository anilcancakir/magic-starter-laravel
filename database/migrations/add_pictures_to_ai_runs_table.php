<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The pictures of a run: where each file lies, its type, side, label, size and expiry. The files themselves are on
 * the disk `magic-starter.ai_runs.pictures.disk` names.
 *
 * Additive only: the column is nullable and no existing row is read or rewritten. An application that has not run
 * it keeps recording runs without pictures. It carries no index: only the hourly prune looks for rows that hold
 * some, and building one blocks inserts on a large table. Guarded by `hasColumn`, so a second run is a no-op.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasColumn('ai_runs', 'pictures')) {
            return;
        }

        Schema::table('ai_runs', function (Blueprint $table): void {
            $table->json('pictures')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasColumn('ai_runs', 'pictures')) {
            return;
        }

        Schema::table('ai_runs', function (Blueprint $table): void {
            $table->dropColumn('pictures');
        });
    }
};
