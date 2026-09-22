<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Domain\Accounts\Permission;
use App\Domain\Orders\OrderStatus;
use App\Domain\Promotions\PromotionState;
use App\Domain\Restaurants\RestaurantStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\DispatchAttempt;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\DriverEarning;
use App\Models\Order;
use App\Models\Promotion;
use App\Models\Restaurant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DashboardController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        if (! $request->user()->hasPermissionTo(Permission::AdminDashboardView->value)) {
            throw DomainException::of(ErrorCode::Forbidden);
        }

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
                'stuck' => Delivery::whereIn('stage', $liveStages)
                    ->where('updated_at', '<', now()->subMinutes(15))->count(),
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
        ]);
    }
}
