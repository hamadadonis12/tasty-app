<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Dispatch\DispatchService;
use App\Domain\Accounts\Permission;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Jobs\DispatchReadyOrder;
use App\Models\Delivery;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Orders, from the operator's side.
 *
 * The gap this fills: dispatch does not run on its own when a kitchen marks an
 * order ready. Until somebody runs it, a finished order sits on a counter with
 * no driver and nothing in the platform says so - the delivery list cannot
 * show it, because there is no delivery yet. That is precisely the queue an
 * operator needs to see, so it belongs here rather than behind a console
 * command only a developer has.
 */
final class OrderController extends Controller
{
    use RequiresPermission;

    public function __construct(
        private readonly DispatchService $dispatch,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Orders the kitchen has finished that no driver is carrying.
     */
    public function awaitingDispatch(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminOrderView);

        $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);

        $orders = Order::query()
            ->where('status', OrderStatus::Ready->value)
            /*
             * Waiting means one of two things: no delivery yet, or a delivery
             * nobody is being asked to take. The second used to be invisible
             * here - dispatch had run, found no driver, and created the
             * delivery anyway - so the one queue meant to catch stranded
             * orders missed exactly those.
             *
             * `delivery` is the non-terminal one: an order whose only delivery
             * was cancelled is waiting again.
             */
            ->where(fn ($q) => $q
                ->whereDoesntHave('delivery')
                ->orWhereHas('delivery', fn ($d) => $d
                    ->whereNull('driver_id')
                    ->whereDoesntHave('offers', fn ($o) => $o
                        ->where('status', 'offered')->where('expires_at', '>', now()))))
            ->with(['branch.restaurant', 'customer'])
            ->orderBy('id')
            ->paginate(min((int) $request->integer('per_page', 25), 100));

        $orders->setCollection($orders->getCollection()->map(fn (Order $order): array => [
            'id' => $order->public_id,
            'reference' => $order->reference,
            'status' => $order->status->value,
            'restaurant' => $order->branch?->restaurant?->name,
            'branch' => $order->branch?->name,
            'total_centimes' => $order->total_centimes,
            'placed_at' => $order->created_at?->toIso8601String(),
            'ready_for_seconds' => $order->updated_at === null
                ? null
                : (int) $order->updated_at->diffInSeconds(now()),
        ]));

        return ApiResponse::paginated($orders);
    }

    /**
     * Send a ready order out to drivers.
     *
     * An intervention, not a routine write: it is what an operator does when
     * an order has been sitting ready. Dispatch itself decides who is offered
     * it and in what order - this only starts it.
     */
    public function dispatchOrder(Request $request, string $order): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDeliveryIntervene);

        $model = Order::where('public_id', $order)
            ->with('delivery')
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        if ($model->status !== OrderStatus::Ready) {
            throw DomainException::of(ErrorCode::InvalidStageTransition, [
                'hint' => "Only a ready order can be dispatched. This one is {$model->status->value}.",
            ]);
        }

        /** @var Delivery|null $current */
        $current = $model->delivery;

        if ($current !== null && ! DispatchReadyOrder::isStarved($current)) {
            throw DomainException::of(ErrorCode::InvalidStageTransition, [
                'hint' => __('This order already has a delivery that a driver is taking or being offered.'),
            ]);
        }

        // A starved delivery is offered again rather than duplicated: one
        // order, one live delivery.
        if ($current !== null) {
            $this->dispatch->redispatch($current);
            $delivery = Delivery::query()->findOrFail($current->id);
        } else {
            $delivery = $this->dispatch->dispatch($model);
        }

        $this->audit->record('order.dispatched', subject: $delivery, actor: $request->user());

        /** @var DeliveryStage $stage */
        $stage = $delivery->stage;

        return ApiResponse::data([
            'delivery_id' => $delivery->public_id,
            'stage' => $stage->value,
            'stage_label' => $stage->label(),
            'offers' => $delivery->offers()->count(),
        ], status: 201);
    }
}
