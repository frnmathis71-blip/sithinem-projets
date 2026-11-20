<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Optional photo of a formula, shown on its tile in the Menus tab (the initial on a coloured background without one). */
    public function up(): void
    {
        Schema::table('menu_rules', fn (Blueprint $table) => $table->string('image')->nullable());
    }

    public function down(): void
    {
        Schema::table('menu_rules', fn (Blueprint $table) => $table->dropColumn('image'));
    }
};
