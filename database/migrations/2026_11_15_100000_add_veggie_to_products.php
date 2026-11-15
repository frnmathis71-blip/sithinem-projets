<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Vegetarian dishes and variants show the veggie logo on the menu. Existing dishes start unticked. */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('veggie')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('veggie');
        });
    }
};
