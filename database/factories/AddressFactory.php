<?php

namespace Database\Factories;

use App\Models\Address;
use App\Models\Region;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Address>
 */
class AddressFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'region_id' => Region::factory(),
            'market_id' => fn (array $attributes) => Region::query()->findOrFail($attributes['region_id'])->market_id,
            'recipient_name' => fake()->name(),
            'phone' => '+97150'.fake()->numerify('#######'),
            'city' => fake()->city(),
            'area' => fake()->streetName(),
            'street' => fake()->streetAddress(),
            'building' => fake()->buildingNumber(),
            'is_default' => false,
        ];
    }
}
