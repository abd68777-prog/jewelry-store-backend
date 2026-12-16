<?php

namespace Database\Factories;

use App\Enums\MovementType;
use App\Models\StockLevel;
use App\Models\StockMovement;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StockMovement>
 */
class StockMovementFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'stock_level_id' => StockLevel::factory(),
            'product_variant_id' => fn (array $attributes) => StockLevel::find($attributes['stock_level_id'])->product_variant_id,
            'market_id' => fn (array $attributes) => StockLevel::find($attributes['stock_level_id'])->market_id,
            'type' => MovementType::Inbound,
            'quantity' => 1,
            'quantity_after' => 1,
            'reserved_after' => 0,
        ];
    }
}
