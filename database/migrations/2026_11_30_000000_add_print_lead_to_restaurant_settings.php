<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // How long before pickup the ticket is printed automatically (it used to print as soon as the order arrived).
        Schema::table('restaurant_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('print_lead_minutes')->default(30);
        });
    }

    public function down(): void
    {
        Schema::table('restaurant_settings', function (Blueprint $table) {
            $table->dropColumn('print_lead_minutes');
        });
    }
};
