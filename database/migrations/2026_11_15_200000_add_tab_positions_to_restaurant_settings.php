<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Rank of the "Offres" and "Menus" tabs among the menu's category tabs (first and last by default).
        Schema::table('restaurant_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('offers_tab_position')->default(0);
            $table->unsignedSmallInteger('menus_tab_position')->default(999);
        });
    }

    public function down(): void
    {
        Schema::table('restaurant_settings', function (Blueprint $table) {
            $table->dropColumn(['offers_tab_position', 'menus_tab_position']);
        });
    }
};
