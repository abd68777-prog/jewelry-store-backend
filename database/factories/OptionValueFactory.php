<?php

namespace Database\Factories;

use App\Enums\OptionType;
use App\Models\OptionValue;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OptionValue>
 */
class OptionValueFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => OptionType::Metal,
            'code' => fake()->unique()->lexify('metal-????'),
            'name_ar' => 'ذهب',
            'name_en' => 'Gold',
            'color_hex' => fake()->hexColor(),
            'sort_order' => 0,
            'is_active' => true,
        ];
    }

    public function size(): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => OptionType::Size,
            'code' => fake()->unique()->numerify('size-##'),
            'name_ar' => 'مقاس',
            'name_en' => 'Size',
            'color_hex' => null,
        ]);
    }
}
