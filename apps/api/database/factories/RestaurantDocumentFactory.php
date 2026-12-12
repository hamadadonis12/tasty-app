<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Restaurant;
use App\Models\RestaurantDocument;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for a restaurant paper (close-out A5): an RCCM waiting for
 * review; approved() decides it.
 *
 * @extends Factory<RestaurantDocument>
 */
class RestaurantDocumentFactory extends Factory
{
    protected $model = RestaurantDocument::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'restaurant_id' => Restaurant::factory(),
            'type' => 'rccm',
            'file_path' => 'restaurants/test/'.Str::uuid().'.pdf.enc',
            'status' => 'pending',
        ];
    }

    public function approved(): static
    {
        return $this->state(fn (): array => ['status' => 'approved', 'reviewed_at' => now()]);
    }
}
