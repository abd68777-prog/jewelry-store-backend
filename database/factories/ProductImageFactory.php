<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductImage>
 */
class ProductImageFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->uuid();

        return [
            'product_id' => Product::factory(),
            'path_thumb' => "products/{$name}-thumb.webp",
            'path_gallery' => "products/{$name}-gallery.webp",
            'path_zoom' => "products/{$name}-zoom.webp",
            'sort_order' => 0,
            'is_primary' => false,
        ];
    }
}
