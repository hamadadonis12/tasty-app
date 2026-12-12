<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Dispute;
use App\Models\DisputePhoto;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DisputePhoto> */
class DisputePhotoFactory extends Factory
{
    protected $model = DisputePhoto::class;

    public function definition(): array
    {
        return [
            'dispute_id' => Dispute::factory(),
            'path' => null,
            'width' => 800,
            'height' => 600,
            'size_bytes' => 1000,
            'created_at' => now(),
        ];
    }
}
