<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\PosConnection;
use App\Models\PosIdempotencyKey;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for PosIdempotencyKey: a call in progress.
 *
 * @extends Factory<PosIdempotencyKey>
 */
class PosIdempotencyKeyFactory extends Factory
{
    protected $model = PosIdempotencyKey::class;

    public function definition(): array
    {
        return [
            'pos_connection_id' => PosConnection::factory(),
            'key' => (string) Str::uuid(),
            'request_hash' => hash('sha256', 'x'),
            'created_at' => now(),
        ];
    }
}
