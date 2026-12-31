<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Audit\AuditLogger;
use App\Application\Orders\KitchenEstimate;
use App\Application\Orders\OrderAdjustments;
use App\Application\Orders\OrderStateMachine;
use App\Application\Restaurants\RestaurantAccess;
use App\Domain\Accounts\Permission;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Events\DriverChangeAsked;
use App\Http\Api\V1\Resources\OwnerOrderResource;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderAdjustment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class OrderController extends Controller
{
    /** Why a kitchen asks for another driver. */
    public const DRIVER_CHANGE_REASONS = ['late', 'unreachable', 'wrong_way', 'behaviour', 'other'];

    /** Delivery stages with a driver on the way to or from the restaurant. */
    private const DRIVER_ON_THE_WAY = ['assigned', 'toRestaurant', 'atRestaurant', 'pickedUp', 'toCustomer', 'arrived', 'handover'];

    use ResolvesOwnerBranch;

    public function __construct(
        private readonly OrderStateMachine $orders,
        private readonly RestaurantAccess $access,
        private readonly AuditLogger $audit,
        private readonly KitchenEstimate $estimates,
    ) {}

    /**
     * Orders for one branch, or across all of them.
     *
     * "all" is aggregate reporting and is read-only; the writable endpoints
     * refuse it outright rather than relying on the portal to hide controls.
     */
    public function index(Request $request, string $branch): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(array_map(fn ($s) => $s->value, OrderStatus::cases()))],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'sort' => ['nullable', Rule::in(['placed_at', '-placed_at', 'total_centimes', '-total_centimes'])],
            // Everything not yet finished, filtered by the server (audit
            // OP-07): filtering one page of 25 in the portal lost older live
            // orders.
            'live' => ['nullable', 'boolean'],
            // Orders for later not yet released (G-124), soonest first.
            'scheduled' => ['nullable', 'boolean'],
            // Accepted automatically in the last hour (restaurant ops, item
            // 3): the kitchen screen rings once for each and prints it.
            'auto_accepted' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        if ($branch === 'all') {
            $this->authorizeAggregate($request, Permission::OwnerOrderView);
            $branchIds = $this->access->branchesFor($this->user($request))->pluck('id');
        } else {
            $branchIds = collect([$this->authorizedBranchFor($request, $branch, 'viewOrders')->id]);
        }

        $sort = $validated['sort'] ?? '-placed_at';
        $column = ltrim($sort, '-');

        $orders = Order::query()
            ->whereIn('branch_id', $branchIds)
            // Not the restaurant's until its mobile-money payment is
            // confirmed (tracker RM-21).
            ->visibleToRestaurant()
            ->when(isset($validated['status']), fn ($q) => $q->where('status', $validated['status']))
            // Live is what the kitchen works on now: an order for later is
            // listed apart until it is released (G-124).
            ->when($request->boolean('live'), fn ($q) => $q->whereNotIn('status', [OrderStatus::Delivered->value, OrderStatus::Cancelled->value, OrderStatus::Scheduled->value]))
            ->when($request->boolean('scheduled'), fn ($q) => $q->where('status', OrderStatus::Scheduled->value)->orderBy('scheduled_for'))
            ->when($request->boolean('auto_accepted'), fn ($q) => $q->where('auto_accepted_at', '>=', now()->subHour()))
            ->with(['items', 'customer', 'address', 'branch', 'deliveries.driver.user', 'deliveries.driver.activeVehicle'])
            ->orderBy($column, str_starts_with($sort, '-') ? 'desc' : 'asc')
            ->paginate(min((int) ($validated['per_page'] ?? 25), 100));

        $orders->setCollection(
            $orders->getCollection()->map(fn (Order $o): array => OwnerOrderResource::make($o))
        );

        return ApiResponse::paginated($orders, ['scope' => $branch]);
    }

    public function show(Request $request, string $order): JsonResponse
    {
        return ApiResponse::data(OwnerOrderResource::make($this->orderFor($request, $order, 'viewOrders'), detailed: true));
    }

    /**
     * Move a kitchen-owned stage.
     */
    public function stage(Request $request, string $order): JsonResponse
    {
        $validated = $request->validate([
            'to_status' => ['required', Rule::in(
                // Only the three the kitchen owns. Dispatched, picked up and
                // delivered are not offered here at all, because a branch able
                // to set them could close out food that never left the counter.
                // Delivered only means "collected at the counter", and only
                // for a pickup order (audit G-131); the state machine refuses
                // it for a delivery.
                array_map(fn ($s) => $s->value, array_filter(
                    OrderStatus::cases(),
                    fn (OrderStatus $s): bool => $s->isKitchenOwned() || $s === OrderStatus::Cancelled || $s === OrderStatus::Delivered,
                ))
            )],
            // With "Another reason" the restaurant says which in a few words
            // (staging report, P12): kept with the order for the restaurant and
            // TastyLife, never shown to the customer.
            'reason' => ['nullable', 'required_if:reason_code,'.CancellationReason::Other->value, 'string', 'min:3', 'max:500'],
            // Why, from a fixed list the customer is shown translated
            // (audit NF-026). The free-text reason is an internal note.
            'reason_code' => ['required_if:to_status,cancelled', 'nullable', Rule::in(CancellationReason::restaurantChoices())],
            // "Accept, ready in 25 minutes" (close-out): moves the customer's
            // arrival window and lock-screen card. Accepted or preparing only.
            'preparation_minutes' => ['nullable', 'integer', 'between:1,'.KitchenEstimate::MAX_MINUTES],
        ]);

        $target = OrderStatus::from($validated['to_status']);
        // Cancelling is its own permission (audit NF-026).
        $model = $this->orderFor($request, $order, $target === OrderStatus::Cancelled ? 'cancelOrders' : 'stageOrders');

        if ($target === OrderStatus::Cancelled) {
            $code = CancellationReason::from((string) $validated['reason_code']);
            $reason = trim((string) ($validated['reason'] ?? '')) ?: $code->value;

            // Once the driver has the food, the kitchen cannot call it back;
            // that is an operations decision (audit OP-02 / G-133).
            $notWithDriver = function (Order $current): bool {
                if ($current->status === OrderStatus::PickedUp) {
                    throw DomainException::of(ErrorCode::InvalidStageTransition, [
                        'from' => $current->status->value,
                        'to' => OrderStatus::Cancelled->value,
                        'hint' => __('The driver already has this order. Contact TastyLife support to cancel it.'),
                    ]);
                }

                return true;
            };

            $notWithDriver($model);

            $updated = DB::transaction(function () use ($model, $target, $request, $reason, $code, $notWithDriver): Order {
                // Checked again on the locked order: the driver may confirm
                // pickup between the read above and the lock (review F3).
                $updated = $this->orders->transition($model, $target, $this->user($request), $reason, $code, $notWithDriver);

                // Every cancellation by a restaurant is on the record.
                $this->audit->record(
                    action: 'order.cancelled_by_restaurant',
                    subject: $updated,
                    actor: $this->user($request),
                    reason: $reason,
                    after: ['code' => $code->value],
                );

                return $updated;
            });
        } else {
            $updated = $this->orders->kitchenTransition($model, $target, $this->user($request));

            if (isset($validated['preparation_minutes'])) {
                $this->estimates->record($updated, (int) $validated['preparation_minutes']);
            }
        }

        return ApiResponse::data(OwnerOrderResource::make(
            $updated->load(['items', 'customer', 'address', 'deliveries.driver.user', 'deliveries.driver.activeVehicle']),
            detailed: true,
        ));
    }

    /**
     * An order the caller may act on in the given way.
     *
     * Membership of the branch is checked first and answered with not-found,
     * so an order at someone else's restaurant is indistinguishable from one
     * that does not exist. The ability is checked second and answered with
     * forbidden: by then the caller can already see the branch.
     */
    /**
     * Take an item off an accepted order (audit G-131): the kitchen ran out
     * after accepting. The totals are recomputed, the customer is told, and
     * any refund owed is recorded.
     */
    public function adjust(Request $request, string $order): JsonResponse
    {
        $validated = $request->validate([
            'order_item_id' => ['required', 'uuid'],
            'quantity' => ['required', 'integer', 'min:1', 'max:50'],
            'reason' => ['required', Rule::in(OrderAdjustment::REASONS)],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $model = $this->orderFor($request, $order, 'stageOrders');

        app(OrderAdjustments::class)->takeOff(
            $model,
            $validated['order_item_id'],
            (int) $validated['quantity'],
            $validated['reason'],
            $validated['note'] ?? null,
            $this->user($request),
        );

        return ApiResponse::data(OwnerOrderResource::make(
            $this->orderFor($request, $order, 'viewOrders'),
            detailed: true,
        ), status: 201);
    }

    /**
     * "Change" beside the driver (portal redesign): the kitchen asks
     * TastyLife for another driver. The restaurant never reassigns a
     * delivery itself; operations gets an urgent case and decides.
     */
    public function changeDriver(Request $request, string $order): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', Rule::in(self::DRIVER_CHANGE_REASONS)],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        $model = $this->orderFor($request, $order, 'stageOrders');
        $delivery = $model->deliveries
            ->filter(fn ($d) => $d->driver_id !== null && in_array($d->stage?->value ?? $d->stage, self::DRIVER_ON_THE_WAY, true))
            ->sortByDesc('id')->first();
        if ($delivery === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'hint' => __('This order has no driver on the way to change.'),
            ]);
        }

        DriverChangeAsked::dispatch($model->id, (int) $delivery->id, (int) $this->user($request)->id, $validated['reason'], $validated['note'] ?? null);

        return ApiResponse::data(['asked' => true], status: 202);
    }

    private function orderFor(Request $request, string $publicId, string $ability): Order
    {
        // An order still waiting for its payment is answered like one that
        // does not exist (tracker RM-21): nothing to see, nothing to start.
        $order = Order::where('public_id', $publicId)
            ->visibleToRestaurant()
            ->with(['items.modifiers', 'customer', 'address', 'branch', 'deliveries.driver.user', 'deliveries.driver.activeVehicle'])
            ->first();

        if ($order === null || ! $this->access->canAccessBranch($this->user($request), $order->branch)) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        Gate::forUser($this->user($request))->authorize($ability, $order->branch);

        return $order;
    }
}
