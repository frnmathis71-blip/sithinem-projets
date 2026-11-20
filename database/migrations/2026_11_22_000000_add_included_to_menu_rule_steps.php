<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A step can be "included": every available article of its category comes with the menu, without a choice
     * (two nems and two pik kaï in the kids' menu, for instance). Existing steps stay choices.
     */
    public function up(): void
    {
        Schema::table('menu_rule_steps', fn (Blueprint $table) => $table->boolean('included')->default(false));
    }

    public function down(): void
    {
        Schema::table('menu_rule_steps', fn (Blueprint $table) => $table->dropColumn('included'));
    }
};
