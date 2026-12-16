<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Driver;
use App\Models\DriverShift;
use App\Models\FleetPartner;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for DriverShift: four hours tomorrow.
 *
 * @extends Factory<DriverShift>
 */
class DriverShiftFactory extends Factory
{
    protected $model = DriverShift::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'driver_id' => Driver::factory(),
            'fleet_partner_id' => FleetPartner::factory(),
            'starts_at' => now()->addDay()->setTime(18, 0),
            'ends_at' => now()->addDay()->setTime(22, 0),
            'status' => 'booked',
        ];
    }
}
