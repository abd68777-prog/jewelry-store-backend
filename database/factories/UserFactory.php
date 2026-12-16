<?php

namespace Database\Factories;

use App\Enums\CustomerType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'clerk_id' => 'user_'.Str::random(27),
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => '+9715'.fake()->numerify('########'),
            'role' => UserRole::Customer,
            'customer_type' => CustomerType::Retail,
            'status' => UserStatus::Active,
            'locale' => 'ar',
            'email_verified_at' => now(),
        ];
    }

    public function admin(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => UserRole::Admin,
        ]);
    }

    public function staff(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => UserRole::Staff,
        ]);
    }

    public function trader(): static
    {
        return $this->state(fn (array $attributes) => [
            'customer_type' => CustomerType::Trader,
        ]);
    }

    /**
     * A user seeded by email who has not signed in through Clerk yet.
     */
    public function withoutClerkAccount(): static
    {
        return $this->state(fn (array $attributes) => [
            'clerk_id' => null,
        ]);
    }

    public function disabled(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => UserStatus::Disabled,
        ]);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
