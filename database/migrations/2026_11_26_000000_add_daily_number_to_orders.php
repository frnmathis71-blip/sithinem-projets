<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Orders are numbered from 1 again each pickup day ("12-221126": the 12th order to collect on 22/11/2026).
 * The day is the one of the slot when the order was placed: a later reschedule keeps the number.
 * Older orders keep their "SN-…" number (both columns null).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->date('number_date')->nullable();
            $table->unsignedInteger('daily_number')->nullable();
            $table->unique(['number_date', 'daily_number']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['number_date', 'daily_number']);
            $table->dropColumn(['number_date', 'daily_number']);
        });
    }
};
