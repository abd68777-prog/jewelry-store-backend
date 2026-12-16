<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-market wholesale switch (FR-WHS add-on) and per-currency daily rate auto-update (FR-CUR-12).
     */
    public function up(): void
    {
        Schema::table('markets', function (Blueprint $table) {
            $table->boolean('wholesale_enabled')->default(true)->after('whatsapp_number');
        });

        Schema::table('currencies', function (Blueprint $table) {
            $table->boolean('auto_update_rate')->default(false)->after('marketing_rounding');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('markets', function (Blueprint $table) {
            $table->dropColumn('wholesale_enabled');
        });

        Schema::table('currencies', function (Blueprint $table) {
            $table->dropColumn('auto_update_rate');
        });
    }
};
