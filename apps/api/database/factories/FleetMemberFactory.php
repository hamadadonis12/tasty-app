<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\FleetMember;
use App\Models\FleetPartner;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for FleetMember: a dispatcher of a new fleet.
 *
 * @extends Factory<FleetMember>
 */
class FleetMemberFactory extends Factory
{
    protected $model = FleetMember::class;

    public function definition(): array
    {
        return [
            'fleet_partner_id' => FleetPartner::factory(),
            'user_id' => User::factory(),
            'role' => FleetMember::DISPATCHER,
        ];
    }
}
