<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Deliveries\DeliveryCalls;
use App\Domain\Accounts\Permission;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\CallSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The in-app calls of one order, for support (docs/ops/in-app-calls.md):
 * who called whom, when, whether it was answered and for how long. There is
 * nothing to listen to: no call is ever recorded. Names are first names, as
 * the two people saw each other; no phone number was involved.
 */
final class CallLogController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    public function forOrder(Request $request, string $order): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminOrderView);

        // Only an order in the administrator's cities (tracker B1; security
        // review): one elsewhere reads as an order with no calls.
        $calls = $this->inAdminCities(CallSession::query(), 'delivery.order.branch.city_id')
            ->whereHas('delivery.order', fn (Builder $q) => $q->where('public_id', $order))
            ->with(['delivery.order.customer', 'delivery.driver.user'])
            ->orderBy('id')
            ->limit(200)
            ->get();

        return ApiResponse::data($calls->map(function (CallSession $call): array {
            $delivery = $call->getRelationValue('delivery');
            $customer = DeliveryCalls::firstName((string) ($delivery?->getRelationValue('order')?->getRelationValue('customer')?->getAttribute('name') ?? ''));
            $driver = DeliveryCalls::firstName((string) ($delivery?->getRelationValue('driver')?->getRelationValue('user')?->getAttribute('name') ?? ''));
            $byCustomer = $call->callerRole() === 'customer';

            return [
                'id' => (string) $call->public_id,
                // 'customer' or 'driver'
                'caller' => $call->callerRole(),
                'caller_name' => $byCustomer ? $customer : $driver,
                'callee_name' => $byCustomer ? $driver : $customer,
                'status' => $call->status(),
                'end_reason' => $call->getAttribute('end_reason'),
                'ended_by' => $call->getAttribute('ended_by'),
                'started_at' => $call->getAttribute('created_at')?->toIso8601String(),
                'answered_at' => $call->answered_at?->toIso8601String(),
                'ended_at' => $call->ended_at?->toIso8601String(),
                'duration_seconds' => $call->getAttribute('duration_seconds'),
            ];
        })->values()->all());
    }
}
