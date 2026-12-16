<?php

namespace Database\Factories;

use App\Enums\CouponType;
use App\Models\Coupon;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Coupon>
 */
class CouponFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => strtoupper(fake()->unique()->bothify('SAVE##??')),
            'type' => CouponType::Percentage,
            'value' => 10,
            'market_id' => null,
            'is_active' => true,
        ];
    }

    /**
     * A fixed discount in USD cents.
     */
    public function fixed(int $usdCents): static
    {
        return $this->state(fn (array $attributes) => ['type' => CouponType::Fixed, 'value' => $usdCents]);
    }
}
