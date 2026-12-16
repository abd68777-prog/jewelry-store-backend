<?php

namespace Database\Factories;

use App\Enums\MarketingRounding;
use App\Models\Currency;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Currency>
 */
class CurrencyFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->lexify('???'),
            'name_ar' => fake()->word(),
            'name_en' => fake()->word(),
            'symbol_ar' => fake()->lexify('?.?'),
            'symbol_en' => fake()->lexify('???'),
            'decimals' => 2,
            'rate_per_usd' => '1.00000000',
            'rounding_multiple' => 1,
            'marketing_rounding' => MarketingRounding::None,
            'rate_updated_at' => now(),
        ];
    }

    public function aed(): static
    {
        return $this->state(fn (array $attributes) => [
            'code' => 'AED',
            'name_ar' => 'درهم إماراتي',
            'name_en' => 'UAE Dirham',
            'symbol_ar' => 'د.إ',
            'symbol_en' => 'AED',
            'decimals' => 2,
            'rate_per_usd' => '3.67250000',
            'rounding_multiple' => 1,
        ]);
    }

    public function kwd(): static
    {
        return $this->state(fn (array $attributes) => [
            'code' => 'KWD',
            'name_ar' => 'دينار كويتي',
            'name_en' => 'Kuwaiti Dinar',
            'symbol_ar' => 'د.ك',
            'symbol_en' => 'KWD',
            'decimals' => 3,
            'rate_per_usd' => '0.30700000',
            'rounding_multiple' => 10,
        ]);
    }

    public function syp(): static
    {
        return $this->state(fn (array $attributes) => [
            'code' => 'SYP',
            'name_ar' => 'ليرة سورية',
            'name_en' => 'Syrian Pound',
            'symbol_ar' => 'ل.س',
            'symbol_en' => 'SYP',
            'decimals' => 0,
            'rate_per_usd' => '13000.00000000',
            'rounding_multiple' => 100,
        ]);
    }

    public function withoutRate(): static
    {
        return $this->state(fn (array $attributes) => [
            'rate_per_usd' => null,
            'rate_updated_at' => null,
        ]);
    }
}
