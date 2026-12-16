<?php

namespace Database\Factories;

use App\Enums\MarketCode;
use App\Enums\PaymentMethod;
use App\Models\Market;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Market>
 */
class MarketFactory extends Factory
{
    /**
     * Define the model's default state: the GCC market.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => MarketCode::Gcc,
            'name_ar' => 'الخليج',
            'name_en' => 'GCC',
            'payment_method' => PaymentMethod::Stripe,
            'free_shipping_threshold_cents' => null,
            'whatsapp_number' => fake()->e164PhoneNumber(),
            'is_default' => true,
        ];
    }

    public function syria(): static
    {
        return $this->state(fn (array $attributes) => [
            'code' => MarketCode::Sy,
            'name_ar' => 'سوريا',
            'name_en' => 'Syria',
            'payment_method' => PaymentMethod::ShamCash,
            'is_default' => false,
        ]);
    }
}
