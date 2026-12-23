<?php

use AnilcanCakir\MagicStarter\Support\MigrationHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

/**
 * Ties a push device to the access token its report came with.
 *
 * The foreign key deletes the row with the token, so every way a session ends
 * (a sign-out, a revoked session, a prune, a delete of the application's own)
 * ends the device's pushes without having to know this table.
 *
 * NULL on every row that was there before and on a report that came without a
 * token (a cookie session). Such a row stays reachable; the next report from
 * the device fills it in.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasColumn('push_devices', 'personal_access_token_id')) {
            return;
        }

        $tokens = (new (Sanctum::personalAccessTokenModel()))->getTable();

        Schema::table('push_devices', function (Blueprint $table) use ($tokens): void {
            MigrationHelper::foreignKey($table, 'personal_access_token_id')
                ->nullable()
                ->index()
                ->constrained($tokens)
                ->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasColumn('push_devices', 'personal_access_token_id')) {
            return;
        }

        Schema::table('push_devices', function (Blueprint $table): void {
            $table->dropForeign(['personal_access_token_id']);
            $table->dropIndex(['personal_access_token_id']);
            $table->dropColumn('personal_access_token_id');
        });
    }
};
