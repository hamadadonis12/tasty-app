<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Delivery;
use App\Models\DispatchOffer;
use App\Models\Driver;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for DispatchOffer (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<DispatchOffer>
 */
class DispatchOfferFactory extends Factory
{
    protected $model = DispatchOffer::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'delivery_id' => Delivery::factory(),
            'driver_id' => Driver::factory(),
            // A live offer, the first driver asked, 45 seconds to answer.
            'status' => 'offered',
            'rank' => 1,
            'expires_at' => now()->addSeconds(45),
            'offered_at' => now(),
        ];
    }
}
