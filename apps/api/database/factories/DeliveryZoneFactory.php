<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\City;
use App\Models\DeliveryZone;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for DeliveryZone (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<DeliveryZone>
 */
class DeliveryZoneFactory extends Factory
{
    protected $model = DeliveryZone::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'name' => fake()->words(2, true),
            'city_id' => City::factory(),
        ];
    }
}
