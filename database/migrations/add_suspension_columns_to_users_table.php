<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'suspended_at')) {
                $table->timestamp('suspended_at')->nullable();
            }

            // Not a timestamp: staff choose this date, and MySQL's timestamp ends in January 2038.
            if (! Schema::hasColumn('users', 'suspended_until')) {
                $table->dateTime('suspended_until')->nullable();
            }

            if (! Schema::hasColumn('users', 'suspension_reason')) {
                $table->string('suspension_reason', 255)->nullable();
            }

            if (! Schema::hasColumn('users', 'suspension_note')) {
                $table->text('suspension_note')->nullable();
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
