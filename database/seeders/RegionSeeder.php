<?php

namespace Database\Seeders;

use App\Enums\MarketCode;
use App\Enums\RegionType;
use App\Models\Currency;
use App\Models\Market;
use App\Models\Region;
use Illuminate\Database\Seeder;

/**
 * Seeds the six GCC countries and the fourteen Syrian governorates (ISO 3166-1 / 3166-2 codes).
 * Shipping fees start at 0: the client supplies the real fees (SRS §2.5) and the admin enters them.
 */
class RegionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $gcc = Market::where('code', MarketCode::Gcc)->firstOrFail();
        $syria = Market::where('code', MarketCode::Sy)->firstOrFail();
        $currencyIds = Currency::pluck('id', 'code');

        $countries = [
            ['code' => 'AE', 'name_ar' => 'الإمارات', 'name_en' => 'United Arab Emirates', 'phone_code' => '+971', 'currency' => 'AED'],
            ['code' => 'SA', 'name_ar' => 'السعودية', 'name_en' => 'Saudi Arabia', 'phone_code' => '+966', 'currency' => 'SAR'],
            ['code' => 'QA', 'name_ar' => 'قطر', 'name_en' => 'Qatar', 'phone_code' => '+974', 'currency' => 'QAR'],
            ['code' => 'KW', 'name_ar' => 'الكويت', 'name_en' => 'Kuwait', 'phone_code' => '+965', 'currency' => 'KWD'],
            ['code' => 'BH', 'name_ar' => 'البحرين', 'name_en' => 'Bahrain', 'phone_code' => '+973', 'currency' => 'BHD'],
            ['code' => 'OM', 'name_ar' => 'عُمان', 'name_en' => 'Oman', 'phone_code' => '+968', 'currency' => 'OMR'],
        ];

        $governorates = [
            ['code' => 'SY-DI', 'name_ar' => 'دمشق', 'name_en' => 'Damascus'],
            ['code' => 'SY-RD', 'name_ar' => 'ريف دمشق', 'name_en' => 'Rif Dimashq'],
            ['code' => 'SY-HL', 'name_ar' => 'حلب', 'name_en' => 'Aleppo'],
            ['code' => 'SY-HI', 'name_ar' => 'حمص', 'name_en' => 'Homs'],
            ['code' => 'SY-HM', 'name_ar' => 'حماة', 'name_en' => 'Hama'],
            ['code' => 'SY-LA', 'name_ar' => 'اللاذقية', 'name_en' => 'Latakia'],
            ['code' => 'SY-TA', 'name_ar' => 'طرطوس', 'name_en' => 'Tartus'],
            ['code' => 'SY-ID', 'name_ar' => 'إدلب', 'name_en' => 'Idlib'],
            ['code' => 'SY-DR', 'name_ar' => 'درعا', 'name_en' => 'Daraa'],
            ['code' => 'SY-SU', 'name_ar' => 'السويداء', 'name_en' => 'As-Suwayda'],
            ['code' => 'SY-QU', 'name_ar' => 'القنيطرة', 'name_en' => 'Quneitra'],
            ['code' => 'SY-DY', 'name_ar' => 'دير الزور', 'name_en' => 'Deir ez-Zor'],
            ['code' => 'SY-HA', 'name_ar' => 'الحسكة', 'name_en' => 'Al-Hasakah'],
            ['code' => 'SY-RA', 'name_ar' => 'الرقة', 'name_en' => 'Raqqa'],
        ];

        foreach ($countries as $sortOrder => $country) {
            Region::updateOrCreate(
                ['market_id' => $gcc->id, 'code' => $country['code']],
                [
                    'currency_id' => $currencyIds[$country['currency']],
                    'type' => RegionType::Country,
                    'name_ar' => $country['name_ar'],
                    'name_en' => $country['name_en'],
                    'phone_code' => $country['phone_code'],
                    'sort_order' => $sortOrder,
                ],
            );
        }

        foreach ($governorates as $sortOrder => $governorate) {
            Region::updateOrCreate(
                ['market_id' => $syria->id, 'code' => $governorate['code']],
                [
                    'currency_id' => $currencyIds['SYP'],
                    'type' => RegionType::Governorate,
                    'name_ar' => $governorate['name_ar'],
                    'name_en' => $governorate['name_en'],
                    'phone_code' => '+963',
                    'sort_order' => $sortOrder,
                ],
            );
        }
    }
}
