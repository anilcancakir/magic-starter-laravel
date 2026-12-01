<?php

use AnilcanCakir\MagicStarter\MagicStarter;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gives the BILLABLE SUBJECT the store that will charge it again, on whichever
 * table `magic-starter.billing.billable` names.
 *
 * `plan_provider` names the rail that granted the tier, which is the store
 * subscription reaching furthest into the future. A subject can also hold a
 * shorter subscription on the OTHER store that still renews, or that the store
 * is still retrying a charge for, while the furthest one is cancelled. The
 * deletion refusal has to send the owner to the store that will charge them,
 * and `plan_provider` would name the one they already cancelled.
 *
 * Written by the RevenueCat feeder alone, from the same authoritative read as
 * the entitlement: `app_store` or `play_store`, NULL when no store will charge
 * again or the rail has not said. Nullable with no backfill: the next store
 * event writes it, and the deletion refusal falls back to `plan_provider`
 * while it is NULL.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Additive only: no existing column is read, written or altered.
     */
    public function up(): void
    {
        $table = $this->billableTable();

        if (Schema::hasColumn($table, 'plan_charging_provider')) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->string('plan_charging_provider', 32)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     *
     * Recoverable: the next store event writes it again from RevenueCat.
     */
    public function down(): void
    {
        $table = $this->billableTable();

        if (! Schema::hasColumn($table, 'plan_charging_provider')) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->dropColumn('plan_charging_provider');
        });
    }

    /**
     * Resolve the table the billable lives on, refusing an absent one.
     *
     * Mirrors the provenance migration's refusal: a table the token names and
     * the database does not have is a configuration mistake, and `migrate` is
     * the cheapest place to say so.
     *
     * @throws RuntimeException
     */
    private function billableTable(): string
    {
        $model = MagicStarter::billableModel();
        $table = (new $model)->getTable();

        if (! Schema::hasTable($table)) {
            throw new RuntimeException(sprintf(
                'Cannot add the charging store: table [%s] does not exist. It is resolved from '
                . '[magic-starter.billing.billable] through MagicStarter::billableModel(), which '
                . 'answered [%s]. Either that key names a subject this application does not have, or '
                . 'the migration creating [%s] has not run yet.',
                $table,
                $model,
                $table,
            ));
        }

        return $table;
    }
};
