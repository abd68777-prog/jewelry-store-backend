<?php

namespace Database\Seeders;

use App\Enums\OptionType;
use App\Models\OptionValue;
use Illuminate\Database\Seeder;

/**
 * Seeds the default metal/colour values of FR-CAT-05 (gold, silver, rose). Sizes are added by the admin
 * per product type (FR-SET-04).
 */
class OptionValueSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $metals = [
            ['code' => 'gold', 'name_ar' => 'ذهبي', 'name_en' => 'Gold', 'color_hex' => '#D4AF37'],
            ['code' => 'silver', 'name_ar' => 'فضي', 'name_en' => 'Silver', 'color_hex' => '#C0C0C0'],
            ['code' => 'rose', 'name_ar' => 'روز', 'name_en' => 'Rose gold', 'color_hex' => '#B76E79'],
        ];

        foreach ($metals as $position => $metal) {
            OptionValue::firstOrCreate(
                ['type' => OptionType::Metal, 'code' => $metal['code']],
                [...$metal, 'sort_order' => $position],
            );
        }
    }
}
