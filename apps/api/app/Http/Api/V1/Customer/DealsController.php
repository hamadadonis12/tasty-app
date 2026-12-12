<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Promotions\OfferPricing;
use App\Domain\Restaurants\RestaurantStatus;
use App\Http\Api\V1\Resources\RestaurantOfferPresenter;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\City;
use App\Models\Offer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Deals: the restaurant offers a customer can use right now (restaurant
 * portal, "Offers"), in a city. Only offers that are active, approved,
 * inside their dates and happy-hour times and not used up, at restaurants
 * that take orders. Checkout applies them by itself; this list is for
 * finding them.
 */
final class DealsController extends Controller
{
    public function __construct(private readonly OfferPricing $pricing) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(['city_id' => ['nullable', 'uuid']]);
        $cityId = isset($validated['city_id']) ? City::where('public_id', $validated['city_id'])->value('id') : null;

        $branches = Branch::query()
            ->whereHas('restaurant', fn ($q) => $q->where('status', RestaurantStatus::Active->value))
            ->whereIn('restaurant_id', Offer::query()->select('restaurant_id')->where('state', 'active')->where('review_status', 'approved'))
            ->when($cityId !== null, fn ($q) => $q->where('city_id', $cityId))
            ->with('restaurant')
            ->orderBy('id')
            ->limit(200)
            ->get();

        $deals = [];
        foreach ($branches as $branch) {
            $timezone = (string) ($branch->getAttribute('timezone') ?: 'Africa/Kinshasa');
            foreach ($this->pricing->visibleAt($branch) as $offer) {
                $deals[] = self::deal($offer, $branch, $timezone);
            }
        }

        return ApiResponse::data($deals);
    }

    /** @return array<string, mixed> */
    public static function deal(Offer $offer, Branch $branch, string $timezone): array
    {
        return [
            'id' => $offer->getAttribute('public_id'),
            'kind' => $offer->getAttribute('kind')?->value,
            'restaurant' => ['id' => $branch->restaurant->public_id, 'name' => $branch->restaurant->name],
            'branch' => ['id' => $branch->public_id, 'name' => $branch->name],
            'ends_at' => $offer->getAttribute('ends_at')?->toIso8601String(),
        ] + RestaurantOfferPresenter::customerText($offer, $timezone);
    }
}
