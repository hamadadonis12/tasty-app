<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Restaurant;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Branch> */
class BranchFactory extends Factory
{
    protected $model = Branch::class;

    public function definition(): array
    {
        return [
            'restaurant_id' => Restaurant::factory(),
            'name' => fake()->streetName(),
            'address' => fake()->address(),
            // Gombe, Kinshasa. The model derives h3_cell from these on save.
            'lat' => -4.3167,
            'lng' => 15.3000,
            'timezone' => 'Africa/Kinshasa',
            'status' => 'active',
            'preparation_minutes' => 20,
        ];
    }

    public function at(float $lat, float $lng): static
    {
        return $this->state(fn (): array => ['lat' => $lat, 'lng' => $lng]);
    }

    public function inLimete(): static
    {
        return $this->at(-4.3667, 15.3667);
    }
}
