<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Branch;
use App\Models\BranchSpecialDay;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BranchSpecialDay> */
class BranchSpecialDayFactory extends Factory
{
    protected $model = BranchSpecialDay::class;

    public function definition(): array
    {
        return [
            'branch_id' => Branch::factory(),
            'date' => now()->toDateString(),
            'channel' => 'all',
            'closed' => true,
        ];
    }

    public function hours(string $opens, string $closes): static
    {
        return $this->state(fn (): array => ['closed' => false, 'opens_at' => $opens, 'closes_at' => $closes]);
    }
}
