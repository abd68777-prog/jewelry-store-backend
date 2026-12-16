<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductVariant>
 */
class ProductVariantFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'metal_id' => null,
            'size_id' => null,
            'sku' => strtoupper(fake()->unique()->bothify('JW-####-??-V##')),
            'is_active' => true,
            'sort_order' => 0,
        ];
    }
}
