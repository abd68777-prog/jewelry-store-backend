<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Payment attempts: a Stripe Checkout session, or an uploaded Sham Cash receipt with its review
     * (FR-PAY-09, FR-SC-02..06). Receipts are stored on the private disk.
     */
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('method', 16);
            $table->string('status', 24)->index();
            $table->unsignedBigInteger('amount');
            $table->char('currency', 3);
            $table->string('stripe_session_id')->nullable()->unique();
            $table->string('stripe_payment_intent_id')->nullable()->index();
            $table->string('receipt_path')->nullable();
            $table->string('receipt_mime', 50)->nullable();
            $table->string('transaction_number', 100)->nullable();
            $table->string('customer_note', 500)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
