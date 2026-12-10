<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\LiveActivityToken;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for LiveActivityToken (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<LiveActivityToken>
 */
class LiveActivityTokenFactory extends Factory
{
    protected $model = LiveActivityToken::class;

    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'user_id' => User::factory(),
            'token' => Str::random(64),
            'locale' => 'fr',
        ];
    }
}
