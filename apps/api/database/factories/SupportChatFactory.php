<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\SupportChat;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SupportChat> */
class SupportChatFactory extends Factory
{
    protected $model = SupportChat::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'status' => 'waiting',
            'language' => 'fr',
            'first_response_due_at' => now()->addMinutes(3),
        ];
    }
}
