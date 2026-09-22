<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Restaurants\RestaurantStatus;
use App\Models\Restaurant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Restaurant> */
class RestaurantFactory extends Factory
{
    protected $model = Restaurant::class;

    public function definition(): array
    {
        $name = fake()->unique()->company();

        return [
            'name' => $name,
            'slug' => Str::slug($name).'-'.fake()->unique()->numberBetween(1, 99999),
            'description' => fake()->sentence(),
            'status' => RestaurantStatus::Active,
        ];
    }

    public function suspended(string $reason = 'Suspended for testing'): static
    {
        return $this->state(fn (): array => [
            'status' => RestaurantStatus::Suspended,
            'status_reason' => $reason,
        ]);
    }

    public function pending(): static
    {
        return $this->state(fn (): array => ['status' => RestaurantStatus::Pending]);
    }

    public function closed(): static
    {
        return $this->state(fn (): array => ['status' => RestaurantStatus::Closed]);
    }
}
