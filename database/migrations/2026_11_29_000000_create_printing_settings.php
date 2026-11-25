<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Single row: the printer chosen in the back-office and what the printing agent last reported.
        Schema::create('printing_settings', function (Blueprint $table) {
            $table->id();
            $table->string('printer')->nullable();
            $table->unsignedSmallInteger('width_mm')->default(80);
            $table->json('available_printers')->nullable();
            $table->timestamp('agent_seen_at')->nullable();
            $table->timestamps();
        });
        DB::table('printing_settings')->insert(['width_mm' => 80, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('printing_settings');
    }
};
