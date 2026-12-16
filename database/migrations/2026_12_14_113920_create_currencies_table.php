<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('currencies', function (Blueprint $table) {
            $table->id();
            $table->char('code', 3)->unique();
            $table->string('name_ar');
            $table->string('name_en');
            $table->string('symbol_ar', 16);
            $table->string('symbol_en', 16);
            $table->unsignedTinyInteger('decimals');
            $table->decimal('rate_per_usd', total: 20, places: 8)->nullable();
            $table->unsignedInteger('rounding_multiple')->default(1);
            $table->string('marketing_rounding', 32)->default('none');
            $table->timestamp('rate_updated_at')->nullable();
            $table->foreignId('rate_updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('currencies');
    }
};
