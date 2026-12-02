<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Branch;
use App\Models\BranchClosure;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BranchClosure> */
class BranchClosureFactory extends Factory
{
    protected $model = BranchClosure::class;

    public function definition(): array
    {
        return [
            'branch_id' => Branch::factory(),
            'starts_at' => now(),
            'ends_at' => now()->addHours(4),
            'reason' => 'Power cut',
        ];
    }

    public function indefinite(): static
    {
        return $this->state(fn (): array => ['ends_at' => null]);
    }
}
