<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Driver;
use App\Models\FleetDriverNote;
use App\Models\FleetPartner;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for FleetDriverNote: a delivery company note on one of its drivers.
 *
 * @extends Factory<FleetDriverNote>
 */
class FleetDriverNoteFactory extends Factory
{
    protected $model = FleetDriverNote::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'fleet_partner_id' => FleetPartner::factory(),
            'driver_id' => Driver::factory(),
            'body' => fake()->sentence(),
        ];
    }
}
