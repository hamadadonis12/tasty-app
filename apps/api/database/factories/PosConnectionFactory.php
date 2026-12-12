<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Branch;
use App\Models\PartnerApp;
use App\Models\PosConnection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for PosConnection: a pending production connection of a new
 * branch to a new POS provider.
 *
 * @extends Factory<PosConnection>
 */
class PosConnectionFactory extends Factory
{
    protected $model = PosConnection::class;

    public function definition(): array
    {
        return [
            'partner_app_id' => fn () => PartnerApp::factory()->create(['scopes' => ['pos:integrate']])->id,
            'branch_id' => fn () => Branch::factory()->create()->id,
            'restaurant_id' => fn (array $attributes) => (int) Branch::query()->whereKey($attributes['branch_id'])->value('restaurant_id'),
            'environment' => PosConnection::PRODUCTION,
            'status' => PosConnection::PENDING,
        ];
    }

    public function active(): static
    {
        return $this->state(fn () => ['status' => PosConnection::ACTIVE, 'enabled_at' => now()]);
    }

    public function sandbox(): static
    {
        return $this->state(fn () => ['environment' => PosConnection::SANDBOX]);
    }
}
