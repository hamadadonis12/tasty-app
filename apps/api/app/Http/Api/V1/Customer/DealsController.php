<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Customers\ServiceabilityService;
use App\Application\Promotions\OfferPricing;
use App\Domain\Restaurants\RestaurantStatus;
use App\Http\Api\V1\Resources\RestaurantOfferPresenter;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\City;
use App\Models\Offer;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Deals: the restaurant offers a customer can use right now (restaurant
 * portal, "Offers"), in a city. Only offers that are active, approved,
 * inside their dates and happy-hour times and not used up, at restaurants
 * that take orders. Checkout applies them by itself; this list is for
 * finding them.
 *
 * With lat and lng, only branches that deliver to that point (the customer
 * app's Offers screen and restaurant rows, close-out): the city-wide list is
 * capped and would leave out nearby branches in a big city.
 */
final class DealsController extends Controller
{
    public function __construct(
        private readonly OfferPricing $pricing,
        private readonly ServiceabilityService $serviceability,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'city_id' => ['nullable', 'uuid'],
            'lat' => ['nullable', 'required_with:lng', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'required_with:lat', 'numeric', 'between:-180,180'],
        ]);
        $cityId = isset($validated['city_id']) ? City::where('public_id', $validated['city_id'])->value('id') : null;

        $branches = isset($validated['lat'], $validated['lng'])
            ? $this->deliveringTo((float) $validated['lat'], (float) $validated['lng'])
            : Branch::query()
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

    /**
     * The branches that deliver to this point and whose restaurant has an
     * offer on.
     *
     * @return EloquentCollection<int, Branch>
     */
    private function deliveringTo(float $lat, float $lng): EloquentCollection
    {
        $withOffers = Offer::query()->where('state', 'active')->where('review_status', 'approved')
            ->distinct()->pluck('restaurant_id')->map(fn ($id): int => (int) $id)->all();

        $branches = [];
        foreach ($this->serviceability->serviceableBranches($lat, $lng) as $row) {
            if (in_array((int) $row['branch']->getAttribute('restaurant_id'), $withOffers, true)) {
                $branches[] = $row['branch'];
            }
        }

        $collection = new EloquentCollection($branches);
        $collection->load('restaurant');

        return $collection;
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
            // The numbers behind the headline, for a short badge in the app
            // ("20% off", "Free delivery").
            'percent_bps' => (int) $offer->getAttribute('percent_bps'),
            'amount_minor' => (int) $offer->getAttribute('amount_minor'),
            'currency' => (string) $offer->getAttribute('currency'),
            'buy_quantity' => $offer->getAttribute('buy_quantity') === null ? null : (int) $offer->getAttribute('buy_quantity'),
            'get_quantity' => $offer->getAttribute('get_quantity') === null ? null : (int) $offer->getAttribute('get_quantity'),
        ] + RestaurantOfferPresenter::customerText($offer, $timezone);
    }
}
