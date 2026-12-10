<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Branch;
use App\Models\OrderQuote;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for OrderQuote (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<OrderQuote>
 */
class OrderQuoteFactory extends Factory
{
    protected $model = OrderQuote::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'branch_id' => Branch::factory(),
            'cart_hash' => hash('sha256', Str::random(16)),
            'menu_hash' => hash('sha256', Str::random(16)),
            'pricing' => [],
            'total_centimes' => 1,
            'expires_at' => now(),
        ];
    }
}
