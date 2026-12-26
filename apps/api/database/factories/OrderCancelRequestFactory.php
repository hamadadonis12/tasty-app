<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Order;
use App\Models\OrderCancelRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for OrderCancelRequest: a cancel and refund waiting for a second administrator.
 *
 * @extends Factory<OrderCancelRequest>
 */
class OrderCancelRequestFactory extends Factory
{
    protected $model = OrderCancelRequest::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'order_id' => Order::factory(),
            'requested_by' => User::factory(),
            'reason_code' => 'operations',
            'who_pays' => 'restaurant',
            'note' => fake()->sentence(),
            'amount_minor' => 2_500_000,
            'currency' => 'CDF',
            'status' => 'pending',
        ];
    }
}
