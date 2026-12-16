<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductSpec;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductSpec>
 */
class ProductSpecFactory extends Factory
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
            'name_ar' => 'العيار',
            'name_en' => 'Karat',
            'value_ar' => '18 قيراط',
            'value_en' => '18K',
            'sort_order' => 0,
        ];
    }
}
