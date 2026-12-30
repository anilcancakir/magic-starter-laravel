<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The staff member who started the work a run belongs to, when it was started by hand.
 *
 * Additive only: the column is nullable without a default, so no existing row is read or rewritten. An
 * application that has not run it keeps recording runs without the starter. A plain string with no foreign
 * key, like `team_id`, so a run outlives the account. Guarded by `hasColumn`, so a second run is a no-op.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasColumn('ai_runs', 'started_by')) {
            return;
        }

        Schema::table('ai_runs', function (Blueprint $table): void {
            $table->string('started_by', 255)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasColumn('ai_runs', 'started_by')) {
            return;
        }

        Schema::table('ai_runs', function (Blueprint $table): void {
            $table->dropColumn('started_by');
        });
    }
};
