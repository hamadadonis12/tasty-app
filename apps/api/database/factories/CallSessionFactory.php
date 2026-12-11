<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\CallSession;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<CallSession> */
class CallSessionFactory extends Factory
{
    protected $model = CallSession::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'delivery_id' => Delivery::factory(),
            'order_id' => fn (array $a): int => (int) Delivery::query()->whereKey($a['delivery_id'])->value('order_id'),
            'driver_id' => Driver::factory(),
            'caller_role' => 'customer',
            'caller_user_id' => User::factory(),
            'callee_user_id' => User::factory(),
            'status' => CallSession::RINGING,
            'ringing_until' => now()->addSeconds(45),
        ];
    }
}
