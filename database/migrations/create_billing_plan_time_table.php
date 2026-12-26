<?php

use AnilcanCakir\MagicStarter\Support\MigrationHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Billing plan time table: the free time a billable holds without a payment
 * behind it, one row for its local trial and one row per earned month.
 *
 * A row with no `starts_at` waits; `starts_at` and `ends_at` say when it runs;
 * `ended_at` plus `end_reason` (`ran`, `superseded` or `revoked`) close it.
 * `remaining_seconds` is set once a paid subscription interrupted a month, and
 * is what is left of it. `replaced_provider` and `replaced_event_at` remember
 * the last word of the paid rail this time took over from, so a late delivery
 * of an older one cannot take the record back.
 *
 * The unique index is what makes a local trial once-only and a host's key
 * count once, whatever two workers do. `billable_type` and `billable_id` carry
 * no foreign key, the shape `billing_grants` uses; the rows leave with the
 * account, in the delete actions.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('billing_plan_time')) {
            return;
        }

        Schema::create('billing_plan_time', function (Blueprint $table): void {
            MigrationHelper::primaryKey($table);

            // Short enough that the unique index fits MySQL's 3072 bytes.
            $table->string('billable_type', 191);
            $table->string('billable_id', 64);
            $table->string('kind', 16);
            $table->string('key', 191);
            $table->unsignedSmallInteger('sequence');

            $table->string('plan', 255);
            $table->string('reason', 500);
            $table->unsignedInteger('remaining_seconds')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('ended_at')->nullable()->index();
            $table->string('end_reason', 32)->nullable();
            $table->string('replaced_provider', 32)->nullable();
            $table->timestamp('replaced_event_at')->nullable();

            $table->timestamps();

            $table->unique([
                'billable_type',
                'billable_id',
                'kind',
                'key',
                'sequence',
            ], 'billing_plan_time_once');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('billing_plan_time');
    }
};
