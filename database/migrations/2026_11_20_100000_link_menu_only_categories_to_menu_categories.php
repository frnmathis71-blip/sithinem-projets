<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A category reserved for menus can belong to a menu category ("Plat enfant" → "Menu enfant"): the formulas of that
     * menu category are then made of steps drawing only from its product categories.
     */
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->foreignId('menu_category_id')->nullable()->constrained('menu_categories')->nullOnDelete();
        });
        // The kids' categories go with an existing kids' menu category, when there is one.
        $kidsMenus = DB::table('menu_categories')->whereRaw('LOWER(name) LIKE ?', ['%enfant%'])->orderBy('id')->value('id');
        if ($kidsMenus !== null) {
            DB::table('categories')->where('menu_only', true)->whereIn('name', ['Plat enfant', 'Accompagnement enfant', 'Dessert enfant', 'Boisson enfant'])
                ->whereNull('menu_category_id')->update(['menu_category_id' => $kidsMenus]);
        }
    }

    public function down(): void
    {
        Schema::table('categories', fn (Blueprint $table) => $table->dropConstrainedForeignId('menu_category_id'));
    }
};
