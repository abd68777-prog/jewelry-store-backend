<?php

namespace Database\Factories;

use App\Enums\ProductStatus;
use App\Models\Category;
use App\Models\Market;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->words(3, true);

        return [
            'category_id' => Category::factory(),
            'sku' => strtoupper(fake()->unique()->bothify('JW-####-??')),
            'name_ar' => 'خاتم '.$name,
            'name_en' => ucfirst($name).' ring',
            'slug_ar' => 'khatem-'.Str::slug($name),
            'slug_en' => Str::slug($name).'-ring',
            'description_ar' => 'وصف المنتج',
            'description_en' => fake()->sentence(),
            'price_cents' => fake()->numberBetween(50, 2000) * 100,
            'status' => ProductStatus::Draft,
        ];
    }

    public function published(): static
    {
        return $this->state(fn (array $attributes) => ['status' => ProductStatus::Published]);
    }

    public function archived(): static
    {
        return $this->state(fn (array $attributes) => ['status' => ProductStatus::Archived]);
    }

    /**
     * Make the product visible in the given markets (FR-CAT-14).
     */
    public function visibleIn(Market ...$markets): static
    {
        return $this->afterCreating(fn (Product $product) => $product->markets()->attach(collect($markets)->pluck('id')));
    }
}
