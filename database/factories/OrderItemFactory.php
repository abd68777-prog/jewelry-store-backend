<?php

namespace Database\Factories;

use App\Enums\PriceType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderItem>
 */
class OrderItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'product_variant_id' => ProductVariant::factory(),
            'product_id' => fn (array $attributes) => ProductVariant::query()->findOrFail($attributes['product_variant_id'])->product_id,
            'sku' => fn (array $attributes) => ProductVariant::query()->findOrFail($attributes['product_variant_id'])->sku,
            'name_ar' => 'خاتم',
            'name_en' => 'Ring',
            'options' => ['metal' => null, 'size' => null],
            'quantity' => 1,
            'price_type' => PriceType::Retail,
            'unit_price' => 36725,
            'line_total' => fn (array $attributes) => $attributes['unit_price'] * $attributes['quantity'],
            'unit_price_usd_cents' => 10000,
            'line_total_usd_cents' => fn (array $attributes) => $attributes['unit_price_usd_cents'] * $attributes['quantity'],
        ];
    }
}
