<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\City;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for City (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<City>
 */
class CityFactory extends Factory
{
    protected $model = City::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'code' => Str::lower(Str::random(12)),
            'name' => fake()->words(2, true),
            'country_code' => 'CD',
            'timezone' => 'Africa/Kinshasa',
            'currency' => 'CDF',
        ];
    }
}
