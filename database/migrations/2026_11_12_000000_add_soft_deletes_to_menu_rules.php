<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Formulas can be archived like products and offers, then restored from the archive page. */
    public function up(): void
    {
        Schema::table('menu_rules', function (Blueprint $table) {
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('menu_rules', fn (Blueprint $table) => $table->dropSoftDeletes());
    }
};
