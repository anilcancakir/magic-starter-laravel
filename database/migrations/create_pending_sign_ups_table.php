<?php

use AnilcanCakir\MagicStarter\Support\MigrationHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pending sign-ups table: one row per registration that waits for its address to be proven.
 *
 * No account exists yet, so what the registration asked for is held here: the password as its hash, the other
 * validated fields in `input`. The handle, the mailed link and the reset token are kept as keyed hashes alone.
 * `email` is not unique, since two sign-ups for one address may stand beside each other; `user_id` and `stamp` are
 * set once one of them is proven.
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
        if (Schema::hasTable('pending_sign_ups')) {
            return;
        }

        Schema::create('pending_sign_ups', function (Blueprint $table): void {
            MigrationHelper::primaryKey($table);
            $table->string('email')->index();
            $table->char('handle_hash', 64)->nullable()->unique();
            $table->char('link_hash', 64)->nullable();
            $table->string('password')->nullable();
            $table->json('input')->nullable();
            MigrationHelper::foreignKey($table, 'user_id')
                ->nullable()
                ->constrained('users')
                ->cascadeOnDelete();
            $table->char('stamp', 64)->nullable();
            $table->char('reset_hash', 64)->nullable();
            $table->timestamp('reset_expires_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            // The prune reads it.
            $table->timestamp('expires_at')->index();

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pending_sign_ups');
    }
};
