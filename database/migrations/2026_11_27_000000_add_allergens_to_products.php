<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Allergens of each dish (EU regulation 1169/2011): null = not filled in yet, [] = none of the 14.
 * Dishes already listed in config/allergens.php (the /allergenes table) are filled in from it, matched on their name.
 */
return new class extends Migration
{
    private const LABELS = ['gluten' => 'Gluten', 'crustaceans' => 'Crustacés', 'eggs' => 'Œufs', 'fish' => 'Poisson', 'peanuts' => 'Arachides', 'soy' => 'Soja', 'milk' => 'Lait',
        'nuts' => 'Fruits à coque', 'celery' => 'Céleri', 'mustard' => 'Moutarde', 'sesame' => 'Sésame', 'sulphites' => 'Sulfites', 'lupin' => 'Lupin', 'molluscs' => 'Mollusques'];

    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->json('allergens')->nullable();
        });
        $codes = array_flip(array_map('mb_strtolower', self::LABELS));
        $known = [];
        foreach (config('allergens.tables', []) as $table) {
            foreach ($table['dishes'] as $dish => $present) {
                $list = [];
                foreach ($table['allergens'] as $index => $label) {
                    if (($present[$index] ?? false) && isset($codes[mb_strtolower($label)])) {
                        $list[] = $codes[mb_strtolower($label)];
                    }
                }
                $known[mb_strtolower(trim($dish))] = $list;
            }
        }
        foreach (DB::table('products')->get(['id', 'name', 'variant_label']) as $product) {
            $names = [mb_strtolower(trim($product->name.' '.($product->variant_label ?? ''))), mb_strtolower(trim($product->name))];
            foreach ($names as $name) {
                if (isset($known[$name])) {
                    DB::table('products')->where('id', $product->id)->update(['allergens' => json_encode($known[$name])]);
                    break;
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('allergens');
        });
    }
};
