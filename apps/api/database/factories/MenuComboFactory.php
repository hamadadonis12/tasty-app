<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\MenuCombo;
use App\Models\Restaurant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for MenuCombo (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<MenuCombo>
 */
class MenuComboFactory extends Factory
{
    protected $model = MenuCombo::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'restaurant_id' => Restaurant::factory(),
            'name' => fake()->words(2, true),
            'price_centimes' => 1,
        ];
    }
}
