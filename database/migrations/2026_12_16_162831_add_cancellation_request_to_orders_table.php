<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A customer's request to cancel a confirmed order, and why staff declined it.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('cancellation_requested_at')->nullable()->index();
            $table->string('cancellation_reason', 500)->nullable();
            $table->timestamp('cancellation_declined_at')->nullable();
            $table->string('cancellation_decline_reason', 500)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['cancellation_requested_at']);
            $table->dropColumn(['cancellation_requested_at', 'cancellation_reason', 'cancellation_declined_at', 'cancellation_decline_reason']);
        });
    }
};
