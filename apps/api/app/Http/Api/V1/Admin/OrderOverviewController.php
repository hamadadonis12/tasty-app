<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Settlements\Commission;
use App\Domain\Accounts\Permission;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\DriverLocation;
use App\Models\Order;
use App\Models\OrderCancelRequest;
use App\Support\Security\ContactMask;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The admin order page of the portal redesign (Dec 2026), in one read:
 * the steps with their times, the people on the order, where the driver is
 * and how far is left, and how the money splits between the restaurant,
 * the driver and TastyLife.
 *
 * Phone numbers are masked; "Show number" stays the audited way to see one.
 */
final class OrderOverviewController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    public function __construct(private readonly Commission $commission) {}

    public function __invoke(Request $request, string $order): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminOrderView);

        /** @var Order $model */
        $model = $this->inAdminCities(Order::where('public_id', $order), 'branch.city_id')
            ->with(['branch.restaurant', 'customer', 'deliveries.driver.user', 'deliveries.driver.fleetPartner', 'deliveries.driver.activeVehicle'])
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $deliveries = $model->deliveries->sortByDesc('id');
        /** @var Delivery|null $delivery */
        $delivery = $deliveries->first(fn (Delivery $d): bool => $d->stage !== DeliveryStage::Reassigned) ?? $deliveries->first();
        $driver = $delivery?->driver;
        $branch = $model->branch;
        $restaurantId = (int) ($branch?->restaurant_id ?? 0);
        $now = CarbonImmutable::now();

        // Where the driver is and how far is left, while the food is on its way.
        $live = null;
        if ($delivery !== null && $driver !== null && ! in_array($delivery->stage, [DeliveryStage::Delivered, DeliveryStage::Cancelled, DeliveryStage::Reassigned], true)) {
            $at = DriverLocation::query()->whereKey($driver->getAttribute('current_location_id'))->first();
            $drop = $model->dropoff();
            $toRestaurant = in_array($delivery->stage->value, Delivery::BEFORE_PICKUP, true);
            $target = $toRestaurant ? ['lat' => $branch?->lat, 'lng' => $branch?->lng] : ['lat' => $drop['lat'] ?? null, 'lng' => $drop['lng'] ?? null];
            $live = [
                'driver' => $at === null ? null : ['lat' => round((float) $at->lat, 4), 'lng' => round((float) $at->lng, 4), 'at' => $at->recorded_at?->toIso8601String()],
                'restaurant' => $branch?->lat === null ? null : ['lat' => (float) $branch->lat, 'lng' => (float) $branch->lng],
                'customer' => ($drop['lat'] ?? null) === null ? null : ['lat' => round((float) $drop['lat'], 3), 'lng' => round((float) $drop['lng'], 3)],
                'heading_to' => $toRestaurant ? 'restaurant' : 'customer',
                'km_left' => $at !== null && $target['lat'] !== null ? round(self::km((float) $at->lat, (float) $at->lng, (float) $target['lat'], (float) $target['lng']), 1) : null,
                'arrives_at' => $delivery->dropoff_eta_at?->toIso8601String(),
            ];
        }

        $late = null;
        if ($delivery?->dropoff_eta_at !== null && $live !== null && $delivery->dropoff_eta_at->lt($now->subMinutes(10))) {
            $late = (int) $delivery->dropoff_eta_at->copy()->addMinutes(10)->diffInMinutes($now, true);
        }

        // The money: what the customer paid and who gets what.
        $commission = $restaurantId > 0 ? $this->commission->forOrder($model, $restaurantId) : 0;
        $rule = $restaurantId > 0 ? $this->commission->ruleAt($restaurantId, CarbonImmutable::instance($model->placed_at ?? $model->created_at ?? $now)) : null;
        $subtotal = (int) $model->subtotal_centimes;
        $offer = (int) $model->getAttribute('offer_discount_centimes');
        $restaurantGets = max(0, $subtotal - $commission - $offer);
        $driverGets = $delivery === null ? 0 : (int) $delivery->payout_centimes + (int) $delivery->getAttribute('busy_bonus_centimes');
        $total = (int) $model->total_centimes;

        $iso = fn ($v): ?string => $v?->toIso8601String();
        $currency = (string) ($model->currency ?? 'CDF');
        $pending = OrderCancelRequest::query()->where('order_id', $model->getKey())->where('status', 'pending')->with('requester')->first();

        return ApiResponse::data([
            'steps' => [
                ['key' => 'placed', 'at' => $iso($model->placed_at ?? $model->created_at)],
                ['key' => 'accepted', 'at' => $iso($model->accepted_at)],
                ['key' => 'ready', 'at' => $iso($model->ready_at)],
                ['key' => 'picked_up', 'at' => $iso($delivery?->picked_up_at)],
                ['key' => 'delivered', 'at' => $iso($model->delivered_at)],
            ],
            'cancelled_at' => $iso($model->cancelled_at),
            'late_minutes' => $late,
            'people' => [
                'customer' => $model->customer === null ? null : [
                    'id' => $model->customer->public_id,
                    'name' => $model->customer->name,
                    'phone' => ContactMask::phone($model->customer->getAttribute('phone')),
                    'area' => $model->dropoffArea(),
                ],
                'restaurant' => $branch === null ? null : [
                    'id' => $branch->restaurant?->public_id,
                    'name' => $branch->restaurant?->name,
                    'branch' => $branch->name,
                    'ready_by' => $iso($model->getAttribute('estimated_ready_at')),
                    'ready_at' => $iso($model->ready_at),
                ],
                'driver' => $driver === null ? null : [
                    'id' => $driver->public_id,
                    'name' => $driver->user?->name,
                    'phone' => ContactMask::phone($driver->user?->getAttribute('phone')),
                    'company' => $driver->fleetPartner?->name,
                    'vehicle' => $driver->activeVehicle?->type?->value,
                    'rating' => (int) $driver->getAttribute('rating_count') > 0
                        ? round((int) $driver->getAttribute('rating_total') / (int) $driver->getAttribute('rating_count'), 1) : null,
                    'live_orders' => Delivery::query()->where('driver_id', $driver->getKey())
                        ->whereNotIn('stage', [DeliveryStage::Delivered->value, DeliveryStage::Cancelled->value, DeliveryStage::Reassigned->value])->count(),
                    'delivery_id' => $delivery?->public_id,
                    'can_reassign' => $delivery !== null && in_array($delivery->stage->value, Delivery::BEFORE_PICKUP, true),
                ],
            ],
            'live' => $live,
            // Cancel and refund: above the limit, without the finance
            // permission, a second administrator approves (OrderCancelController).
            'cancel' => [
                'limit_minor' => OrderCancelController::limitFor($currency),
                'needs_approval' => $model->getAttribute('paid_at') !== null
                    && $total > OrderCancelController::limitFor($currency)
                    && ! $request->user()->hasPermissionTo(Permission::AdminFinanceManage->value),
                // Gives back above the limit without a second admin.
                'may_approve' => $request->user()->hasPermissionTo(Permission::AdminFinanceManage->value),
                // Already given back in parts, to the wallet.
                'parts_given_minor' => (int) OrderCancelRequest::query()->where('order_id', $model->getKey())
                    ->where('kind', 'part')->where('status', 'approved')->sum('amount_minor'),
                'waiting' => $pending === null ? null : [
                    'id' => $pending->public_id,
                    'by' => $pending->requester?->name,
                    'at' => $iso($pending->created_at),
                    'who_pays' => $pending->getAttribute('who_pays'),
                ],
            ],
            'money' => [
                'currency' => (string) ($model->currency ?? 'CDF'),
                'customer_paid' => $total,
                'payment_method' => $model->getRawOriginal('payment_method'),
                'restaurant_gets' => $restaurantGets,
                'commission_percent' => $rule === null ? null : round((int) $rule->getAttribute('percent_bps') / 100, 1),
                'driver_gets' => $driverGets,
                'driver_company' => $driver?->fleetPartner?->name,
                // What is left: commission, fees, and the delivery fee after the
                // driver. The tip is outside the total and all the driver's.
                'tastylife_keeps' => $total - $restaurantGets - $driverGets,
                'tip' => (int) $model->getAttribute('tip_centimes'),
            ],
        ]);
    }

    /** Straight-line distance in kilometres. */
    private static function km(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1.0, sqrt($a)));
    }
}
