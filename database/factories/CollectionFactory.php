<?php

namespace Database\Factories;

use App\Models\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Collection>
 */
class CollectionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->words(2, true);

        return [
            'name_ar' => 'مجموعة '.$name,
            'name_en' => ucfirst($name),
            'slug_ar' => 'majmoua-'.Str::slug($name),
            'slug_en' => Str::slug($name).'-collection',
            'sort_order' => 0,
            'show_on_home' => false,
            'is_active' => true,
        ];
    }
}
