<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Dispute;
use App\Models\DisputePhoto;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for DisputePhoto (plan S2): a row with no file behind it, as a
 * photo looks once the retention period has removed it. Tests that need the
 * file go through DisputePhotos::add.
 *
 * @extends Factory<DisputePhoto>
 */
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
        ];
    }
}
