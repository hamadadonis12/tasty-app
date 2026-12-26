<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Order;
use App\Models\OrderChatMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for OrderChatMessage: the restaurant writing to the driver about an order.
 *
 * @extends Factory<OrderChatMessage>
 */
class OrderChatMessageFactory extends Factory
{
    protected $model = OrderChatMessage::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'order_id' => Order::factory(),
            'branch_id' => fn (array $a): int => (int) Order::query()->whereKey($a['order_id'])->value('branch_id'),
            'thread' => 'driver',
            'sender_role' => 'restaurant',
            'sender_user_id' => User::factory(),
            'body' => fake()->sentence(),
            'created_at' => now(),
        ];
    }
}
