<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Application\Cities\CityDirectory;
use App\Models\FleetPartner;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for FleetPartner (docs/fleet/README.md): an active fleet in the
 * default city.
 *
 * @extends Factory<FleetPartner>
 */
class FleetPartnerFactory extends Factory
{
    protected $model = FleetPartner::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'name' => fake()->unique()->company(),
            'city_id' => fn (): int => app(CityDirectory::class)->defaultId(),
            'status' => 'active',
        ];
    }
}
