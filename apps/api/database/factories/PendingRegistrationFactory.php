<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\PendingRegistration;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for PendingRegistration (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<PendingRegistration>
 */
class PendingRegistrationFactory extends Factory
{
    protected $model = PendingRegistration::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'first_name' => fake()->word(),
            'last_name' => fake()->word(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => '+2438'.fake()->unique()->numerify('########'),
            'expires_at' => now(),
        ];
    }
}
