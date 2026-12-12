<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Delivery;
use App\Models\DeliveryChatMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DeliveryChatMessage> */
class DeliveryChatMessageFactory extends Factory
{
    protected $model = DeliveryChatMessage::class;

    public function definition(): array
    {
        return [
            'delivery_id' => Delivery::factory(),
            'order_id' => fn (array $attributes): int => (int) Delivery::query()->whereKey($attributes['delivery_id'])->value('order_id'),
            'sender_role' => 'customer',
            'sender_user_id' => 1,
            'body' => 'Hello',
            'created_at' => now(),
        ];
    }
}
