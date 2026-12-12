<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\VoucherBatch;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<VoucherBatch> */
class VoucherBatchFactory extends Factory
{
    protected $model = VoucherBatch::class;

    public function definition(): array
    {
        return ['name' => fake()->words(2, true), 'prefix' => 'TL', 'quantity' => 10];
    }
}
