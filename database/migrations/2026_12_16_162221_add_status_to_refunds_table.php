<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stripe refunds can stay pending or fail after they were created (FR-PAY-11).
     */
    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->string('status', 16)->default('succeeded')->after('currency');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropColumn('status');
        });
    }
};
