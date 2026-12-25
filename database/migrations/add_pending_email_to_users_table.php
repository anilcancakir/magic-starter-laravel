<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Not unique: two accounts may wait for one address, and the first to prove it gets it.
            if (! Schema::hasColumn('users', 'pending_email')) {
                $table->string('pending_email')->nullable();
            }

            // A keyed hash of the mailed code or link, never the value itself.
            if (! Schema::hasColumn('users', 'pending_email_secret')) {
                $table->string('pending_email_secret', 64)->nullable();
            }

            if (! Schema::hasColumn('users', 'pending_email_guesses')) {
                $table->unsignedSmallInteger('pending_email_guesses')->default(0);
            }

            if (! Schema::hasColumn('users', 'pending_email_expires_at')) {
                $table->timestamp('pending_email_expires_at')->nullable();
            }
        });
    }

    /**
     * Leaves the columns in place: up() skips one the application already had, so a rollback
     * cannot tell the application's column from this migration's, and dropping it would delete
     * the application's data. A re-run of up() finds the columns and changes nothing.
     */
    public function down(): void
    {
        //
    }
};
