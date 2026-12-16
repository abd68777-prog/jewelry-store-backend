<?php

namespace Database\Factories;

use App\Models\Market;
use App\Models\ProductVariant;
use App\Models\StockLevel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StockLevel>
 */
class StockLevelFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_variant_id' => ProductVariant::factory(),
            'market_id' => Market::factory(),
            'quantity' => fake()->numberBetween(0, 20),
            'reserved' => 0,
        ];
    }
}
