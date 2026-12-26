<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Driver;
use App\Models\DriverShiftRequest;
use App\Models\FleetPartner;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for DriverShiftRequest: a driver asking their delivery company for a day off.
 *
 * @extends Factory<DriverShiftRequest>
 */
class DriverShiftRequestFactory extends Factory
{
    protected $model = DriverShiftRequest::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'fleet_partner_id' => FleetPartner::factory(),
            'driver_id' => Driver::factory(),
            'kind' => DriverShiftRequest::DAY_OFF,
            'day' => now()->addDays(3)->toDateString(),
            'status' => 'pending',
        ];
    }
}
