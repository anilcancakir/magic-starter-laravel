<?php

use AnilcanCakir\MagicStarter\Support\MigrationHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Billing sales table: the sales record of the `sales-record` feature, one row per sale, refund, started
 * trial or auto-renewal switched off.
 *
 * `record_key` says what a row is and is unique, which is what makes a redelivery, a retried job and every
 * reconcile sweep write one row.
 *
 * As `billing_events` does, `billable_type` and `billable_id` carry NO foreign key and are plain strings:
 * deleting an account must not erase what was sold, and the row holds nothing that names a person.
 *
 * Guarded by `hasTable`: this migration creates a table it owns outright, so a second run is a plain no-op.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('billing_sales')) {
            return;
        }

        Schema::create('billing_sales', function (Blueprint $table): void {
            MigrationHelper::primaryKey($table);

            $table->string('record_key', 255)->unique();

            $table->string('billable_type', 255);
            $table->string('billable_id', 255);

            $table->string('provider', 32);
            $table->string('product_id', 255)->nullable();
            $table->string('product_key', 255)->nullable();
            $table->string('kind', 32)->index();

            $table->unsignedBigInteger('gross_minor')->nullable();
            $table->string('currency', 3)->nullable();
            $table->unsignedBigInteger('tax_minor')->nullable();
            $table->decimal('tax_share', 7, 6)->nullable();
            $table->decimal('commission_share', 7, 6)->nullable();

            $table->boolean('sandbox');
            $table->timestamp('occurred_at')->index();
            $table->string('transaction_id', 255);
            $table->string('event_id', 255)->nullable();

            $table->timestamps();

            $table->index([
                'provider',
                'transaction_id',
            ]);

            // The per-subscriber read: one billable, newest first.
            $table->index([
                'billable_type',
                'billable_id',
                'occurred_at',
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('billing_sales');
    }
};
