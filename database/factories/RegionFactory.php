<?php

namespace Database\Factories;

use App\Enums\RegionType;
use App\Models\Currency;
use App\Models\Market;
use App\Models\Region;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Region>
 */
class RegionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'market_id' => Market::factory(),
            'currency_id' => Currency::factory(),
            'type' => RegionType::Country,
            'code' => fake()->unique()->countryCode(),
            'name_ar' => fake()->country(),
            'name_en' => fake()->country(),
            'phone_code' => '+'.fake()->numberBetween(1, 999),
            'shipping_fee_cents' => fake()->numberBetween(0, 5000),
            'is_active' => true,
            'sort_order' => 0,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }
}
