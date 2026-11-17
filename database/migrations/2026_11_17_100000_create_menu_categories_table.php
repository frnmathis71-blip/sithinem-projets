<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Groups of formulas shown as tiles in the "Menus" tab ("Formules classiques", "Formules plat du chef"…).
     * A formula without a group (every formula created before this change) is listed under "Autres".
     */
    public function up(): void
    {
        Schema::create('menu_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('image')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });
        Schema::table('menu_rules', function (Blueprint $table) {
            $table->foreignId('menu_category_id')->nullable()->constrained('menu_categories')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('menu_rules', fn (Blueprint $table) => $table->dropConstrainedForeignId('menu_category_id'));
        Schema::dropIfExists('menu_categories');
    }
};
