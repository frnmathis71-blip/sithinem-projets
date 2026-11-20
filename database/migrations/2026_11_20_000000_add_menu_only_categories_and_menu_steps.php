<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Categories created for the kids' menu, with the type that drives the side choices. */
    private const KIDS_CATEGORIES = ['Plat enfant' => 'main', 'Accompagnement enfant' => 'side', 'Dessert enfant' => 'dessert', 'Boisson enfant' => 'drink'];

    /**
     * Products sold only inside a menu: they inherit the "réservée aux menus" setting of their category.
     * Formulas can now be made of ordered steps, each one drawing from a category (kids' menu, lunch menu…).
     * Existing products, formulas and orders are left untouched: every new column has a neutral default.
     */
    public function up(): void
    {
        Schema::table('categories', fn (Blueprint $table) => $table->boolean('menu_only')->default(false));
        Schema::table('products', fn (Blueprint $table) => $table->unsignedInteger('menu_supplement')->default(0));
        Schema::table('menu_rules', fn (Blueprint $table) => $table->boolean('uses_steps')->default(false));
        Schema::create('menu_rule_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('menu_rule_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->string('label')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->boolean('required')->default(true);
            $table->unsignedTinyInteger('min_choices')->default(1);
            $table->unsignedTinyInteger('max_choices')->default(1);
            // 1-based rank of an earlier step: only the products allowed by the dish chosen there are offered.
            $table->unsignedTinyInteger('depends_on')->nullable();
            $table->timestamps();
        });

        $position = (int) DB::table('categories')->max('position') + 1;
        foreach (self::KIDS_CATEGORIES as $name => $code) {
            $existing = DB::table('categories')->where('name', $name)->first();
            if ($existing) {
                DB::table('categories')->where('id', $existing->id)->update(['menu_only' => true, 'code' => $existing->code ?? $code]);

                continue;
            }
            DB::table('categories')->insert(['name' => $name, 'code' => $code, 'menu_only' => true, 'position' => $position++, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_rule_steps');
        Schema::table('menu_rules', fn (Blueprint $table) => $table->dropColumn('uses_steps'));
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('menu_supplement'));
        Schema::table('categories', fn (Blueprint $table) => $table->dropColumn('menu_only'));
    }
};
