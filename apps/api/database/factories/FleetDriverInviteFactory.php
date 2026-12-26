<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\FleetDriverInvite;
use App\Models\FleetPartner;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for FleetDriverInvite: a delivery company inviting a driver by phone.
 *
 * @extends Factory<FleetDriverInvite>
 */
class FleetDriverInviteFactory extends Factory
{
    protected $model = FleetDriverInvite::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'fleet_partner_id' => FleetPartner::factory(),
            'phone' => '+24381'.fake()->numerify('#######'),
            'name' => fake()->name(),
            'vehicle_type' => 'motorbike',
        ];
    }
}
