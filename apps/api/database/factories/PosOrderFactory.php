<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\PosConnection;
use App\Models\PosOrder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for PosOrder: a sandbox order sent to a new connection.
 *
 * @extends Factory<PosOrder>
 */
class PosOrderFactory extends Factory
{
    protected $model = PosOrder::class;

    public function definition(): array
    {
        return [
            'pos_connection_id' => PosConnection::factory()->sandbox(),
            'sandbox_id' => (string) Str::uuid(),
            'sandbox_status' => 'placed',
            'sent_at' => now(),
        ];
    }
}
