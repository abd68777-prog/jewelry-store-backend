<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Clerk owns credentials, so the password columns are replaced by the Clerk user id.
     * clerk_id is nullable so the owner can be seeded by email and linked on first sign-in.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['password', 'remember_token']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('clerk_id', 64)->nullable()->unique()->after('id');
            $table->string('phone', 20)->nullable()->after('email_verified_at');
            $table->string('role', 16)->default('customer')->after('phone');
            $table->string('customer_type', 16)->default('retail')->after('role');
            $table->string('status', 16)->default('active')->after('customer_type');
            $table->string('locale', 2)->default('ar')->after('status');
            $table->foreignId('last_market_id')->nullable()->after('locale')->constrained('markets')->nullOnDelete();
            $table->softDeletes();

            $table->index('role');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['role']);
            $table->dropUnique(['clerk_id']);
            $table->dropConstrainedForeignId('last_market_id');
            $table->dropSoftDeletes();
            $table->dropColumn(['clerk_id', 'phone', 'role', 'customer_type', 'status', 'locale']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('password')->nullable();
            $table->rememberToken();
        });
    }
};
