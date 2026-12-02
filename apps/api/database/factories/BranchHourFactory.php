<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Branch;
use App\Models\BranchHour;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BranchHour> */
class BranchHourFactory extends Factory
{
    protected $model = BranchHour::class;

    public function definition(): array
    {
        return [
            'branch_id' => Branch::factory(),
            'weekday' => 0,
            'opens_at' => '08:00:00',
            'closes_at' => '22:00:00',
        ];
    }

    public function on(int $weekday, string $opens, string $closes): static
    {
        return $this->state(fn (): array => [
            'weekday' => $weekday,
            'opens_at' => $opens,
            'closes_at' => $closes,
        ]);
    }
}
