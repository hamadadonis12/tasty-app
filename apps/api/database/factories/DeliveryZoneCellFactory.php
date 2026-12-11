<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\DeliveryZone;
use App\Models\DeliveryZoneCell;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for DeliveryZoneCell (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<DeliveryZoneCell>
 */
class DeliveryZoneCellFactory extends Factory
{
    protected $model = DeliveryZoneCell::class;

    public function definition(): array
    {
        return [
            'delivery_zone_id' => DeliveryZone::factory(),
            'h3_cell' => '88838e32c9fffff',
        ];
    }
}
