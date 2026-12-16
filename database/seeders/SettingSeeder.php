<?php

namespace Database\Seeders;

use App\Services\StoreSettings;
use Illuminate\Database\Seeder;

/**
 * Starter content for settings that have no sensible code default (FR-SET-03). Keeps values the admin
 * has already changed.
 */
class SettingSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(StoreSettings $settings): void
    {
        $starterValues = [
            'sham_cash.instructions_ar' => 'حوّل المبلغ المطلوب بالليرة السورية إلى حساب شام كاش المذكور، ثم ارفع صورة الوصل من صفحة الطلب.',
            'sham_cash.instructions_en' => 'Transfer the amount in Syrian pounds to the Sham Cash account above, then upload the receipt from the order page.',
        ];

        $missing = array_filter($starterValues, fn (string $value, string $key): bool => $settings->get($key) === null, ARRAY_FILTER_USE_BOTH);

        if ($missing !== []) {
            $settings->update($missing);
        }
    }
}
