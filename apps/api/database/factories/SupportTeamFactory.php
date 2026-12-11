<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\SupportTeam;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for SupportTeam (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<SupportTeam>
 */
class SupportTeamFactory extends Factory
{
    protected $model = SupportTeam::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'code' => Str::lower(Str::random(24)),
            'name' => fake()->words(2, true),
        ];
    }
}
