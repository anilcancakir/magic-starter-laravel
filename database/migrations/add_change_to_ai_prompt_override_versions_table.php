<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What made a prompt override version, so the history also says who removed an
 * override and when.
 *
 * Additive only: every row from before it is a save, which is the column's
 * default. An application that has not run it keeps its versions as before and
 * records no removal. Guarded by `hasColumn`, so a second run is a no-op.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasColumn('ai_prompt_override_versions', 'change')) {
            return;
        }

        Schema::table('ai_prompt_override_versions', function (Blueprint $table): void {
            $table->string('change', 16)->default('saved');
        });
    }

    /**
     * Reverse the migrations.
     *
     * The removals go with the column: without it they would read as saves.
     */
    public function down(): void
    {
        if (! Schema::hasColumn('ai_prompt_override_versions', 'change')) {
            return;
        }

        DB::table('ai_prompt_override_versions')->where('change', 'removed')->delete();

        Schema::table('ai_prompt_override_versions', function (Blueprint $table): void {
            $table->dropColumn('change');
        });
    }
};
