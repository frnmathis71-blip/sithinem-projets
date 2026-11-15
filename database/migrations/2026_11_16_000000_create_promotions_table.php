<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Promotional offers applied to à la carte dishes: price cut, "buy X get Y" and order discounts.
        Schema::create('promotions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('type', 20);
            $table->string('target_type', 20)->default('all');
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('reward_target_type', 20)->nullable();
            $table->unsignedBigInteger('reward_target_id')->nullable();
            $table->unsignedSmallInteger('buy_quantity')->default(1);
            $table->unsignedSmallInteger('reward_quantity')->default(1);
            $table->string('value_type', 10)->default('percent');
            $table->unsignedInteger('value');
            $table->unsignedInteger('min_total')->nullable();
            $table->unsignedSmallInteger('max_per_order')->nullable();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->json('available_weekdays')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promotions');
    }
};
