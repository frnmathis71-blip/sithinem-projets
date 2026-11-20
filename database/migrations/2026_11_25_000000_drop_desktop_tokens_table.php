<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The Windows application was removed: its sign-in tokens go with it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('desktop_tokens');
    }

    public function down(): void
    {
        Schema::create('desktop_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('token_hash', 64)->unique();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }
};
