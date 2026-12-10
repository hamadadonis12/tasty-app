<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Promotion;
use App\Models\PromotionEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for PromotionEvent (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<PromotionEvent>
 */
class PromotionEventFactory extends Factory
{
    protected $model = PromotionEvent::class;

    public function definition(): array
    {
        return [
            'promotion_id' => Promotion::factory(),
            'to_state' => fake()->word(),
            'occurred_at' => now(),
        ];
    }
}
