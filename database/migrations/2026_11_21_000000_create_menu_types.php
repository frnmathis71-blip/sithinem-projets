<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Product categories of each menu type, in the order the customer goes through them, with their dish type. */
    private const TYPES = [
        'Menu enfant' => ['Plat enfant' => 'main', 'Accompagnement enfant' => 'side', 'Dessert enfant' => 'dessert', 'Boisson enfant' => 'drink'],
        'Menu étudiant' => ['Plat étudiant' => 'main', 'Accompagnement étudiant' => 'side', 'Dessert étudiant' => 'dessert', 'Boisson étudiant' => 'drink'],
    ];

    /**
     * Menu types ("Menu enfant", "Menu étudiant"…): each owns categories reserved for menus, and a formula of that type
     * offers one article of each of them, in order. The type is chosen on the formula itself, no longer through the
     * menu category (tile) it is shown under.
     */
    public function up(): void
    {
        Schema::create('menu_types', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });
        Schema::table('categories', fn (Blueprint $table) => $table->foreignId('menu_type_id')->nullable()->constrained('menu_types')->nullOnDelete());
        Schema::table('menu_rules', fn (Blueprint $table) => $table->foreignId('menu_type_id')->nullable()->constrained('menu_types')->nullOnDelete());

        $position = (int) DB::table('categories')->max('position') + 1;
        $rank = 0;
        foreach (self::TYPES as $type => $categories) {
            $typeId = DB::table('menu_types')->insertGetId(['name' => $type, 'position' => $rank++, 'created_at' => now(), 'updated_at' => now()]);
            foreach ($categories as $name => $code) {
                $existing = DB::table('categories')->where('name', $name)->first();
                if ($existing) {
                    DB::table('categories')->where('id', $existing->id)->update(['menu_only' => true, 'menu_type_id' => $typeId, 'code' => $existing->code ?? $code]);
                } else {
                    DB::table('categories')->insert(['name' => $name, 'code' => $code, 'menu_only' => true, 'menu_type_id' => $typeId, 'position' => $position++, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        }

        // Formulas already made of exactly the categories of a type become formulas of that type.
        $types = DB::table('categories')->whereNotNull('menu_type_id')->orderBy('position')->orderBy('id')->get(['id', 'menu_type_id'])->groupBy('menu_type_id')
            ->map(fn ($rows) => $rows->pluck('id')->map(fn ($id) => (int) $id)->all());
        foreach (DB::table('menu_rules')->where('uses_steps', true)->pluck('id') as $ruleId) {
            $steps = DB::table('menu_rule_steps')->where('menu_rule_id', $ruleId)->orderBy('position')->orderBy('id')->pluck('category_id')->map(fn ($id) => (int) $id)->all();
            foreach ($types as $typeId => $categories) {
                if ($steps !== [] && $steps === $categories) {
                    DB::table('menu_rules')->where('id', $ruleId)->update(['menu_type_id' => $typeId]);
                }
            }
        }

        // Replaced by the menu types.
        Schema::table('categories', fn (Blueprint $table) => $table->dropConstrainedForeignId('menu_category_id'));
    }

    public function down(): void
    {
        Schema::table('categories', fn (Blueprint $table) => $table->foreignId('menu_category_id')->nullable()->constrained('menu_categories')->nullOnDelete());
        Schema::table('menu_rules', fn (Blueprint $table) => $table->dropConstrainedForeignId('menu_type_id'));
        Schema::table('categories', fn (Blueprint $table) => $table->dropConstrainedForeignId('menu_type_id'));
        Schema::dropIfExists('menu_types');
    }
};
