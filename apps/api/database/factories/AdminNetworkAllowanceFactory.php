<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\AdminNetworkAllowance;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for AdminNetworkAllowance (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<AdminNetworkAllowance>
 */
class AdminNetworkAllowanceFactory extends Factory
{
    protected $model = AdminNetworkAllowance::class;

    public function definition(): array
    {
        return [
            'cidr' => fake()->ipv4().'/32',
            'label' => 'Test address',
            'source' => 'manual',
        ];
    }
}
