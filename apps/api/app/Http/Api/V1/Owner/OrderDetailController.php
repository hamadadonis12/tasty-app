<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Cities\CityDirectory;
use App\Application\Drivers\DriverPhoto;
use App\Application\Restaurants\RestaurantAccess;
use App\Application\Settlements\Commission;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Deliveries\PickupCode;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Resources\OrderMoney;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The order page of the redesigned restaurant portal (Dec 2026), beside
 * GET /owner/orders/{order}: what the restaurant receives after TastyLife's
 * fee, the order's timeline with who in the kitchen did what, the driver's
 * photo, rating and pickup code, the driver on the way to the branch (rounded
 * to about 100 metres, only until they collect), and how many orders this
 * customer placed here.
 */
final class OrderDetailController extends Controller
{
    use ResolvesOwnerBranch;

    public function __invoke(Request $request, string $order): JsonResponse
    {
        $model = Order::where('public_id', $order)->visibleToRestaurant()
            ->with(['branch', 'delivery.driver.user', 'delivery.driver.currentLocation'])->first();
        if ($model === null || ! app(RestaurantAccess::class)->canAccessBranch($this->user($request), $model->branch)) {
            throw DomainException::of(ErrorCode::NotFound);
        }
        Gate::forUser($this->user($request))->authorize('viewOrders', $model->branch);

        $restaurantId = (int) ($model->branch?->getAttribute('restaurant_id') ?? 0);
        $commission = app(Commission::class);
        $fee = $restaurantId === 0 ? 0 : $commission->forOrder($model, $restaurantId);
        $rule = $restaurantId === 0 ? null : $commission->ruleAt($restaurantId, CarbonImmutable::instance($model->placed_at ?? $model->created_at ?? now()));
        $offers = OrderMoney::discount($model)['restaurant_pays_centimes'];
        $subtotal = (int) $model->subtotal_centimes;

        $events = OrderEvent::query()->where('order_id', $model->id)->orderBy('occurred_at')->orderBy('id')->get();
        $names = User::query()->whereIn('id', $events->pluck('actor_user_id')->filter()->unique()->all())->pluck('name', 'id');

        $delivery = $model->delivery;
        $active = $delivery instanceof Delivery && $delivery->driver !== null
            && ! in_array($delivery->stage, [DeliveryStage::Reassigned, DeliveryStage::Cancelled], true);
        $beforePickup = $active && in_array($delivery->stage, [DeliveryStage::Assigned, DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant], true);
        $driver = $active ? $delivery->driver : null;
        $location = $beforePickup ? $driver?->currentLocation : null;
        $ratingCount = (int) ($driver?->getAttribute('rating_count') ?? 0);

        return ApiResponse::data([
            'restaurant_money' => [
                'subtotal_centimes' => $subtotal,
                'restaurant_offers_centimes' => $offers,
                'fee_centimes' => $fee,
                'fee_percent' => $rule === null ? null : round((int) $rule->getAttribute('percent_bps') / 100, 2),
                'receives_centimes' => max(0, $subtotal - $offers - $fee),
            ],
            'timeline' => $events->map(fn (OrderEvent $e): array => [
                'status' => (string) $e->getAttribute('to_status'),
                'at' => $e->getAttribute('occurred_at')?->toIso8601String(),
                // The first name only: who in the kitchen did it.
                'by' => $e->getAttribute('actor_user_id') === null ? null : (explode(' ', trim((string) $names->get($e->getAttribute('actor_user_id'))))[0] ?: null),
            ])->values()->all(),
            'driver' => $driver === null ? null : [
                'photo_url' => app(DriverPhoto::class)->url($driver),
                'rating' => $ratingCount > 0 ? round((int) $driver->getAttribute('rating_total') / $ratingCount, 1) : null,
                'rating_count' => $ratingCount,
                // The code the driver shows at the counter (the driver app shows the same).
                'pickup_code' => $beforePickup ? PickupCode::for((string) $delivery->public_id) : null,
            ],
            'approach' => ! $beforePickup ? null : [
                'driver' => $location === null ? null : [
                    'lat' => round((float) $location->lat, 3),
                    'lng' => round((float) $location->lng, 3),
                    'fresh' => $location->isFresh(),
                ],
                'branch' => $model->branch?->getAttribute('lat') === null ? null : [
                    'lat' => (float) $model->branch->getAttribute('lat'),
                    'lng' => (float) $model->branch->getAttribute('lng'),
                ],
            ],
            // TastyLife support for this branch's city: the page's Help button.
            'support' => (function () use ($model): array {
                $city = app(CityDirectory::class)->find((int) ($model->branch?->getAttribute('city_id') ?? 0) ?: null);

                return [
                    'phone' => $city->getAttribute('support_phone'),
                    'whatsapp' => $city->getAttribute('support_whatsapp'),
                    'email' => $city->getAttribute('support_email'),
                ];
            })(),
            'customer_orders_here' => $model->getAttribute('customer_id') === null ? 0 : Order::query()
                ->where('customer_id', $model->getAttribute('customer_id'))
                ->whereHas('branch', fn ($q) => $q->where('restaurant_id', $restaurantId))
                ->where('id', '<=', $model->id)->count(),
        ]);
    }
}
