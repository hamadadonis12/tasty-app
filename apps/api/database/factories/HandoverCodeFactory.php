<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Delivery;
use App\Models\HandoverCode;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for HandoverCode (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<HandoverCode>
 */
class HandoverCodeFactory extends Factory
{
    protected $model = HandoverCode::class;

    public function definition(): array
    {
        return [
            'delivery_id' => Delivery::factory(),
            'code_hash' => hash('sha256', Str::random(16)),
            'expires_at' => now(),
        ];
    }
}
