<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The Stripe page of an open session, so a repeated checkout request returns the same one.
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->text('checkout_url')->nullable()->after('stripe_session_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('checkout_url');
        });
    }
};
