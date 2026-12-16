<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Wholesale account requests (FR-WHS-03..07). One profile per user; its status drives users.customer_type.
     */
    public function up(): void
    {
        Schema::create('trader_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('contact_name');
            $table->string('shop_name');
            $table->foreignId('region_id')->constrained()->restrictOnDelete();
            $table->string('city');
            $table->string('phone', 20);
            $table->string('commercial_register', 64)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 16)->default('pending')->index();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('status_reason', 500)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('trader_profiles');
    }
};
