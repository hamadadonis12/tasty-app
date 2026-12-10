<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\DiscountCode;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for DiscountCode (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<DiscountCode>
 */
class DiscountCodeFactory extends Factory
{
    protected $model = DiscountCode::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'code' => Str::lower(Str::random(24)),
            'kind' => 'percent',
            'percent_bps' => 1000,
            'currency' => 'CDF',
            'starts_at' => now(),
        ];
    }
}
