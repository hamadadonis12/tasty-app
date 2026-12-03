<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Domain\Accounts\Permission;
use App\Domain\Orders\OrderStatus;
use App\Domain\Promotions\PromotionState;
use App\Domain\Restaurants\RestaurantStatus;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\DeliveryFailure;
use App\Models\DispatchAttempt;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\DriverDocument;
use App\Models\DriverEarning;
use App\Models\Order;
use App\Models\Promotion;
use App\Models\Restaurant;
use App\Models\RestaurantApplication;
use App\Models\RiskFlag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DashboardController extends Controller
{
    use RequiresPermission;

    public function __invoke(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDashboardView);

        $today = now()->startOfDay();
        $liveStages = ['offerPending', 'assigned', 'toRestaurant', 'atRestaurant', 'pickedUp', 'toCustomer', 'arrived', 'handover'];

        $offersToday = DispatchOffer::where('offered_at', '>=', $today);
        $offerCount = (clone $offersToday)->count();
        $acceptedCount = (clone $offersToday)->where('status', 'accepted')->count();

        return ApiResponse::data([
            'orders' => [
                'live' => Order::whereIn('status', ['placed', 'accepted', 'preparing', 'ready', 'dispatched', 'picked_up'])->count(),
                'delivered_today' => Order::where('status', OrderStatus::Delivered)->where('delivered_at', '>=', $today)->count(),
                'cancelled_today' => Order::where('status', OrderStatus::Cancelled)->where('cancelled_at', '>=', $today)->count(),
            ],

            'deliveries' => [
                'in_flight' => Delivery::whereIn('stage', $liveStages)->count(),
                /*
                 * A live delivery that has not moved for fifteen minutes. This
                 * is the number an operator actually acts on - "deliveries in
                 * flight" is context, "stuck" is a queue of work.
                 */
                'stuck' => Delivery::query()->stuck()->count(),
                'unassigned' => Delivery::where('stage', 'offerPending')->whereNull('driver_id')->count(),
            ],

            'drivers' => [
                'online' => Driver::where('availability', 'online')->count(),
                'offline' => Driver::where('availability', 'offline')->count(),
                'awaiting_kyc' => Driver::where('kyc_status', 'pending')->count(),
                // Online, approved, but with a fix older than the TTL. They
                // look available and are not dispatchable, which is a support
                // call waiting to happen.
                'stale_location' => Driver::where('availability', 'online')
                    ->whereHas('currentLocation', fn ($q) => $q->where(
                        'recorded_at', '<', now()->subSeconds((int) config('dispatch.location_ttl_seconds'))
                    ))->count(),
            ],

            'dispatch' => [
                'offers_today' => $offerCount,
                'accepted_today' => $acceptedCount,
                'acceptance_rate' => $offerCount > 0 ? round(($acceptedCount / $offerCount) * 100, 1) : null,
                'failed_attempts_today' => DispatchAttempt::where('occurred_at', '>=', $today)
                    ->where('outcome', 'no_drivers_available')->count(),
            ],

            // Work waiting for an operator from the operations features
            // (audits G-118, G-120, G-121, G-131).
            'attention' => [
                'failed_deliveries' => DeliveryFailure::query()->where('status', 'open')->count(),
                'risk_flags' => RiskFlag::query()->where('status', 'open')->count(),
                'orders_on_hold' => Order::query()->whereNotNull('risk_hold_at')->whereNull('risk_released_at')
                    ->whereNotIn('status', ['delivered', 'cancelled'])->count(),
                'restaurant_applications' => RestaurantApplication::query()->where('status', 'submitted')->count(),
                'restaurants_ready_to_open' => Restaurant::query()->where('status', RestaurantStatus::Pending)
                    ->whereNotNull('setup_submitted_at')->count(),
                'documents_expiring' => DriverDocument::query()->where('status', 'approved')->whereNotNull('expires_on')
                    ->where('expires_on', '<=', now('Africa/Kinshasa')->addDays(14)->toDateString())->count(),
            ],

            'restaurants' => [
                'active' => Restaurant::where('status', RestaurantStatus::Active)->count(),
                'pending' => Restaurant::where('status', RestaurantStatus::Pending)->count(),
                'suspended' => Restaurant::where('status', RestaurantStatus::Suspended)->count(),
            ],

            'promotions' => [
                'active' => Promotion::where('state', PromotionState::Active)->count(),
                'scheduled' => Promotion::where('state', PromotionState::Scheduled)->count(),
            ],

            'earnings' => [
                'paid_today_centimes' => (int) DriverEarning::where('earned_at', '>=', $today)->sum('amount_centimes'),
                'entries_today' => DriverEarning::where('earned_at', '>=', $today)->count(),
            ],

            // The last 14 days across every restaurant, Kinshasa calendar,
            // quiet days included.
            'trend' => $this->trend(),

            // Who sold the most in the last 30 days.
            'top_restaurants' => Order::query()
                ->where('orders.status', OrderStatus::Delivered)
                ->where('orders.placed_at', '>=', now()->subDays(30))
                ->join('branches', 'branches.id', '=', 'orders.branch_id')
                ->join('restaurants', 'restaurants.id', '=', 'branches.restaurant_id')
                ->selectRaw('restaurants.name, count(*) as orders, sum(orders.total_centimes) as revenue')
                ->groupBy('restaurants.name')
                ->orderByDesc('revenue')
                ->limit(5)
                ->toBase()
                ->get()
                ->map(fn ($row): array => [
                    'name' => $row->name,
                    'orders' => (int) $row->orders,
                    'revenue_centimes' => (int) $row->revenue,
                ])->all(),
        ]);
    }

    /**
     * @return list<array{date: string, orders: int, delivered: int, revenue_centimes: int}>
     */
    private function trend(): array
    {
        $tz = 'Africa/Kinshasa';
        $start = now($tz)->subDays(13)->startOfDay();

        $rows = Order::query()
            ->where('placed_at', '>=', $start)
            ->selectRaw("to_char(placed_at at time zone '{$tz}', 'YYYY-MM-DD') as day")
            ->selectRaw('count(*) as orders')
            ->selectRaw("count(*) filter (where status = 'delivered') as delivered")
            ->selectRaw("coalesce(sum(total_centimes) filter (where status = 'delivered'), 0) as revenue")
            ->groupBy('day')
            ->get()
            ->keyBy('day');

        $days = [];
        for ($day = $start->copy(); $day->lte(now($tz)); $day->addDay()) {
            $row = $rows->get($day->format('Y-m-d'));
            $days[] = [
                'date' => $day->format('Y-m-d'),
                'orders' => (int) ($row->orders ?? 0),
                'delivered' => (int) ($row->delivered ?? 0),
                'revenue_centimes' => (int) ($row->revenue ?? 0),
            ];
        }

        return $days;
    }
}
