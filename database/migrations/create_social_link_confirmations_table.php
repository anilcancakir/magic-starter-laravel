<?php

use AnilcanCakir\MagicStarter\Support\MigrationHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Social link confirmations table: one row per account and provider identity waiting for the mailbox owner to open
 * the mailed link.
 *
 * The handle of the device that started the sign-in and the mailed link are kept as keyed hashes alone, `stamp` ties
 * the row to the account's password, and `refresh_token` is Apple's grant, encrypted, for the link to keep.
 *
 * Guarded by `hasTable`, so an application that built this table itself keeps its shape.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('social_link_confirmations')) {
            return;
        }

        Schema::create('social_link_confirmations', function (Blueprint $table): void {
            MigrationHelper::primaryKey($table);
            MigrationHelper::foreignKey($table, 'user_id')
                ->constrained('users')
                ->cascadeOnDelete();
            $table->string('provider');
            $table->string('provider_user_id');
            $table->string('tenant_id')->nullable();
            $table->string('email');
            $table->string('client_id')->nullable();
            $table->text('refresh_token')->nullable();
            $table->char('handle_hash', 64)->nullable()->unique();
            $table->char('link_hash', 64)->nullable();
            $table->char('stamp', 64);
            $table->timestamp('confirmed_at')->nullable();
            // The prune reads it. Not a timestamp: MySQL and MariaDB may refuse a second one without a default.
            $table->dateTime('expires_at')->index();

            $table->timestamps();

            $table->unique(['user_id', 'provider', 'provider_user_id'], 'social_link_confirmations_identity_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('social_link_confirmations');
    }
};
