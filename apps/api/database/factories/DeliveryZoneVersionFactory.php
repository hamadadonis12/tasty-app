<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\DeliveryZone;
use App\Models\DeliveryZoneVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for DeliveryZoneVersion (enterprise gaps A4): a small square
 * in Gombe with one cell, saved as a draft.
 *
 * @extends Factory<DeliveryZoneVersion>
 */
class DeliveryZoneVersionFactory extends Factory
{
    protected $model = DeliveryZoneVersion::class;

    public function definition(): array
    {
        return [
            'delivery_zone_id' => DeliveryZone::factory(),
            'version' => 1,
            'status' => 'draft',
            'geometry' => ['type' => 'Polygon', 'coordinates' => [[[15.29, -4.33], [15.31, -4.33], [15.31, -4.31], [15.29, -4.31], [15.29, -4.33]]]],
            'h3_resolution' => 8,
            'cells' => ['88838e32c9fffff'],
            'cell_count' => 1,
        ];
    }
}
