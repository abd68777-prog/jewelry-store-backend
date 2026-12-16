<?php

namespace Database\Seeders;

use App\Enums\MarketingRounding;
use App\Models\Currency;
use Illuminate\Database\Seeder;

/**
 * Seeds the currencies of SRS §5.21. GCC rates are the USD pegs (KWD is basket-pegged, so
 * its rate is an approximation the admin should confirm). SYP is left without a rate: the
 * admin must set it before Syrian prices can be shown (SRS open point 6).
 */
class CurrencySeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $currencies = [
            ['code' => 'AED', 'name_ar' => 'درهم إماراتي', 'name_en' => 'UAE Dirham', 'symbol_ar' => 'د.إ', 'symbol_en' => 'AED', 'decimals' => 2, 'rate_per_usd' => '3.67250000', 'rounding_multiple' => 1],
            ['code' => 'SAR', 'name_ar' => 'ريال سعودي', 'name_en' => 'Saudi Riyal', 'symbol_ar' => 'ر.س', 'symbol_en' => 'SAR', 'decimals' => 2, 'rate_per_usd' => '3.75000000', 'rounding_multiple' => 1],
            ['code' => 'QAR', 'name_ar' => 'ريال قطري', 'name_en' => 'Qatari Riyal', 'symbol_ar' => 'ر.ق', 'symbol_en' => 'QAR', 'decimals' => 2, 'rate_per_usd' => '3.64000000', 'rounding_multiple' => 1],
            ['code' => 'KWD', 'name_ar' => 'دينار كويتي', 'name_en' => 'Kuwaiti Dinar', 'symbol_ar' => 'د.ك', 'symbol_en' => 'KWD', 'decimals' => 3, 'rate_per_usd' => '0.30700000', 'rounding_multiple' => 10],
            ['code' => 'BHD', 'name_ar' => 'دينار بحريني', 'name_en' => 'Bahraini Dinar', 'symbol_ar' => 'د.ب', 'symbol_en' => 'BHD', 'decimals' => 3, 'rate_per_usd' => '0.37600000', 'rounding_multiple' => 10],
            ['code' => 'OMR', 'name_ar' => 'ريال عماني', 'name_en' => 'Omani Rial', 'symbol_ar' => 'ر.ع', 'symbol_en' => 'OMR', 'decimals' => 3, 'rate_per_usd' => '0.38450000', 'rounding_multiple' => 10],
            ['code' => 'SYP', 'name_ar' => 'ليرة سورية', 'name_en' => 'Syrian Pound', 'symbol_ar' => 'ل.س', 'symbol_en' => 'SYP', 'decimals' => 0, 'rate_per_usd' => null, 'rounding_multiple' => 100],
        ];

        foreach ($currencies as $currency) {
            Currency::updateOrCreate(
                ['code' => $currency['code']],
                $currency + [
                    'marketing_rounding' => MarketingRounding::None,
                    'rate_updated_at' => $currency['rate_per_usd'] === null ? null : now(),
                ],
            );
        }
    }
}
