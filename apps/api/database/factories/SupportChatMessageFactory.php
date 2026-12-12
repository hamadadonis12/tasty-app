<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\SupportChat;
use App\Models\SupportChatMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SupportChatMessage> */
class SupportChatMessageFactory extends Factory
{
    protected $model = SupportChatMessage::class;

    public function definition(): array
    {
        return [
            'support_chat_id' => SupportChat::factory(),
            'author' => 'customer',
            'body' => fake()->sentence(),
            'created_at' => now(),
        ];
    }
}
