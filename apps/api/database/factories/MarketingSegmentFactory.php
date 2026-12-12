<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\MarketingSegment;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MarketingSegment> */
class MarketingSegmentFactory extends Factory
{
    protected $model = MarketingSegment::class;

    public function definition(): array
    {
        return ['name' => fake()->words(2, true), 'rules' => []];
    }
}
