<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\CallSession;
use App\Models\CallSignal;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CallSignal> */
class CallSignalFactory extends Factory
{
    protected $model = CallSignal::class;

    public function definition(): array
    {
        return [
            'call_session_id' => CallSession::factory(),
            'sender_role' => 'customer',
            'kind' => 'candidate',
            'payload' => '{"candidate":""}',
            'created_at' => now(),
        ];
    }
}
