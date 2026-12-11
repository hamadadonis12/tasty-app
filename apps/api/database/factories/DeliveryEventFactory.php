<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Delivery;
use App\Models\DeliveryEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for DeliveryEvent (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<DeliveryEvent>
 */
class DeliveryEventFactory extends Factory
{
    protected $model = DeliveryEvent::class;

    public function definition(): array
    {
        return [
            'delivery_id' => Delivery::factory(),
            'to_stage' => fake()->word(),
            'occurred_at' => now(),
        ];
    }
}
