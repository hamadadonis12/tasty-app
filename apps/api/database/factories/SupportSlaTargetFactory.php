<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\SupportSlaTarget;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for SupportSlaTarget (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<SupportSlaTarget>
 */
class SupportSlaTargetFactory extends Factory
{
    protected $model = SupportSlaTarget::class;

    public function definition(): array
    {
        return [
            'priority' => Str::lower(Str::random(16)),
            'response_minutes' => 1,
            'resolution_minutes' => 1,
        ];
    }
}
