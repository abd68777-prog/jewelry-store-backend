<?php

namespace Database\Seeders;

use App\Enums\MarketCode;
use App\Enums\PaymentMethod;
use App\Models\Market;
use Illuminate\Database\Seeder;

/**
 * Seeds the two markets of SRS §2.1. GCC is the default market (SRS open point 7).
 */
class MarketSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        Market::updateOrCreate(
            ['code' => MarketCode::Gcc],
            ['name_ar' => 'الخليج', 'name_en' => 'GCC', 'payment_method' => PaymentMethod::Stripe, 'is_default' => true],
        );

        Market::updateOrCreate(
            ['code' => MarketCode::Sy],
            ['name_ar' => 'سوريا', 'name_en' => 'Syria', 'payment_method' => PaymentMethod::ShamCash, 'is_default' => false],
        );
    }
}
