<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Online card payment (SumUp hosted checkout): one row per checkout, its refunds, the payment settings
     * page (a single row) and who changed which setting when. A guest's phone verification is kept on the order.
     */
    public function up(): void
    {
        Schema::create('payment_settings', function (Blueprint $table) {
            $table->id();
            // Off until the restaurant has checked its SumUp credentials: nothing changes for customers before that.
            $table->boolean('online_enabled')->default(false);
            $table->boolean('onsite_enabled')->default(true);
            $table->string('sumup_mode', 8)->default('test');
            $table->boolean('onsite_requires_verified_phone')->default(true);
            $table->unsignedSmallInteger('payment_timeout_minutes')->default(15);
            $table->string('online_disabled_message', 500)->default('Le paiement en ligne est momentanément indisponible.');
            $table->string('online_label', 120)->default('Payer en ligne maintenant');
            $table->string('online_description', 255)->default('Carte bancaire · paiement sécurisé par SumUp');
            $table->string('onsite_label', 120)->default('Payer sur place au retrait');
            $table->string('onsite_description', 255)->default('Au restaurant, lors du retrait');
            $table->string('notification_emails', 500)->nullable();
            $table->boolean('notify_success')->default(false);
            $table->boolean('notify_failure')->default(true);
            $table->timestamps();
        });
        DB::table('payment_settings')->insert(['id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        Schema::create('payment_setting_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('field', 64);
            $table->string('old_value', 500)->nullable();
            $table->string('new_value', 500)->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 16)->default('sumup');
            $table->string('method', 16)->default('online');
            $table->string('mode', 8);
            // pending, paid, failed, expired.
            $table->string('status', 16)->default('pending')->index();
            $table->unsignedInteger('amount');
            $table->string('currency', 3)->default('EUR');
            $table->string('checkout_reference', 90)->unique();
            $table->string('sumup_checkout_id', 64)->nullable()->unique();
            $table->string('hosted_checkout_url', 2048)->nullable();
            $table->string('transaction_id', 64)->nullable();
            $table->string('transaction_code', 64)->nullable();
            $table->timestamp('valid_until')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->string('failure_reason', 500)->nullable();
            // Only the fields needed to understand the status: no card data.
            $table->json('raw_last_response')->nullable();
            $table->timestamps();
        });

        Schema::create('payment_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // What asked for it (order cancelled, items removed, late payment): one refund per cause, never twice.
            $table->string('reason_key', 120);
            $table->string('reason', 255);
            $table->unsignedInteger('amount');
            // pending, done, failed.
            $table->string('status', 16)->default('pending')->index();
            $table->string('error', 500)->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();
            $table->unique(['payment_id', 'reason_key']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('phone_verified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('phone_verified_at'));
        Schema::dropIfExists('payment_refunds');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('payment_setting_changes');
        Schema::dropIfExists('payment_settings');
    }
};
