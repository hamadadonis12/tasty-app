<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\RestaurantApplication;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for RestaurantApplication (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<RestaurantApplication>
 */
class RestaurantApplicationFactory extends Factory
{
    protected $model = RestaurantApplication::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'restaurant_name' => fake()->word(),
            'contact_name' => fake()->word(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => '+2438'.fake()->unique()->numerify('########'),
            'city' => fake()->word(),
            'address' => fake()->word(),
        ];
    }
}
