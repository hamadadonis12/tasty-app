<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\PartnerApp;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for PartnerApp (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<PartnerApp>
 */
class PartnerAppFactory extends Factory
{
    protected $model = PartnerApp::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'name' => fake()->words(2, true),
            'scopes' => [],
        ];
    }
}
