<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Lao names for the kitchen ticket printed for staff who do not read French (test feature). */
    public function up(): void
    {
        foreach (['products', 'menus', 'offers'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->string('name_lo')->nullable();
            });
        }
        Schema::table('restaurant_settings', function (Blueprint $table) {
            $table->boolean('lao_ticket_button')->default(true);
        });
    }

    public function down(): void
    {
        foreach (['products', 'menus', 'offers'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropColumn('name_lo');
            });
        }
        Schema::table('restaurant_settings', function (Blueprint $table) {
            $table->dropColumn('lao_ticket_button');
        });
    }
};
