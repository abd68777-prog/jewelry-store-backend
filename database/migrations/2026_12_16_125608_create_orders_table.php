<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Orders (SRS §9.1, BR-17, BR-22). Amounts are kept in the order's currency and in USD cents with the fixed
     * rate; the address is a copy. stock_state says whether the pieces are held, deducted or neither.
     */
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('number', 20)->nullable()->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('market_id')->constrained()->restrictOnDelete();
            $table->foreignId('region_id')->constrained()->restrictOnDelete();
            $table->foreignId('coupon_id')->nullable()->constrained()->nullOnDelete();
            $table->string('coupon_code', 50)->nullable();
            $table->string('idempotency_key', 64);
            $table->string('status', 32);
            $table->string('payment_status', 24);
            $table->string('payment_method', 16);
            $table->string('stock_state', 16);

            $table->char('currency', 3);
            $table->unsignedTinyInteger('currency_decimals');
            $table->decimal('rate_per_usd', total: 20, places: 8);
            $table->unsignedBigInteger('subtotal');
            $table->unsignedBigInteger('discount')->default(0);
            $table->unsignedBigInteger('shipping')->default(0);
            $table->unsignedBigInteger('total');
            $table->unsignedBigInteger('subtotal_usd_cents');
            $table->unsignedBigInteger('discount_usd_cents')->default(0);
            $table->unsignedBigInteger('shipping_usd_cents')->default(0);
            $table->unsignedBigInteger('total_usd_cents');

            $table->string('customer_name');
            $table->string('customer_email');
            $table->string('customer_phone', 20)->index();
            $table->json('shipping_address');
            $table->string('locale', 2);
            $table->string('tracking_carrier', 100)->nullable();
            $table->string('tracking_number', 100)->nullable();
            $table->string('tracking_url', 500)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['market_id', 'status', 'created_at']);
            $table->index(['status', 'expires_at']);
            $table->index('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
