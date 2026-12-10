<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Delivery;
use App\Models\DeliveryFailure;
use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for DeliveryFailure (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<DeliveryFailure>
 */
class DeliveryFailureFactory extends Factory
{
    protected $model = DeliveryFailure::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'delivery_id' => Delivery::factory(),
            'order_id' => Order::factory(),
            'reason' => 'customer_unreachable',
            'food_instruction' => fake()->word(),
            'reported_at' => now(),
        ];
    }
}
