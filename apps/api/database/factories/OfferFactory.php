<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Promotions\OfferKind;
use App\Domain\Promotions\OfferReview;
use App\Domain\Promotions\OfferScope;
use App\Domain\Promotions\PromotionState;
use App\Models\Offer;
use App\Models\Restaurant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for Offer (restaurant portal, "Offers"): 10% off the whole menu,
 * running since yesterday; tests set what they care about.
 *
 * @extends Factory<Offer>
 */
class OfferFactory extends Factory
{
    protected $model = Offer::class;

    public function definition(): array
    {
        return [
            'restaurant_id' => Restaurant::factory(),
            'name' => 'Offer '.fake()->word(),
            'kind' => OfferKind::Percent,
            'percent_bps' => 1000,
            'currency' => 'CDF',
            'scope' => OfferScope::Menu,
            'starts_at' => now()->subDay(),
            'state' => PromotionState::Active,
            'review_status' => OfferReview::Approved,
        ];
    }
}
