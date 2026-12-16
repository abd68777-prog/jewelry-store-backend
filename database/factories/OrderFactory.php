<?php

namespace Database\Factories;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\StockState;
use App\Models\Market;
use App\Models\Order;
use App\Models\Region;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    /**
     * Define the model's default state: a new Stripe order in the GCC market, without lines.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'market_id' => Market::factory(),
            'region_id' => fn (array $attributes) => Region::factory()->state(['market_id' => $attributes['market_id']]),
            'idempotency_key' => (string) Str::uuid(),
            'status' => OrderStatus::PendingPayment,
            'payment_status' => PaymentStatus::Unpaid,
            'payment_method' => PaymentMethod::Stripe,
            'stock_state' => StockState::None,
            'currency' => 'AED',
            'currency_decimals' => 2,
            'rate_per_usd' => '3.6725',
            'subtotal' => 36725,
            'total' => 36725,
            'subtotal_usd_cents' => 10000,
            'total_usd_cents' => 10000,
            'customer_name' => fake()->name(),
            'customer_email' => fake()->safeEmail(),
            'customer_phone' => '+97150'.fake()->numerify('#######'),
            'shipping_address' => [
                'region' => ['code' => 'AE', 'name_ar' => 'الإمارات', 'name_en' => 'United Arab Emirates'],
                'recipient_name' => fake()->name(),
                'phone' => '+97150'.fake()->numerify('#######'),
                'city' => fake()->city(),
                'area' => fake()->streetName(),
                'street' => fake()->streetAddress(),
                'building' => fake()->buildingNumber(),
                'address_details' => null,
                'notes' => null,
            ],
            'locale' => 'ar',
        ];
    }

    public function shamCash(): static
    {
        return $this->state(fn (array $attributes) => [
            'payment_method' => PaymentMethod::ShamCash,
        ]);
    }
}
