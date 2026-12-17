<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\FleetPartner;
use App\Models\FleetShiftTarget;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for FleetShiftTarget: three drivers on Monday at 19:00.
 *
 * @extends Factory<FleetShiftTarget>
 */
class FleetShiftTargetFactory extends Factory
{
    protected $model = FleetShiftTarget::class;

    public function definition(): array
    {
        return [
            'fleet_partner_id' => FleetPartner::factory(),
            'weekday' => 1,
            'hour' => 19,
            'drivers_needed' => 3,
        ];
    }
}
