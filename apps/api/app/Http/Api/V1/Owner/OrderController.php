<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Orders\OrderStateMachine;
use App\Application\Restaurants\RestaurantAccess;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Resources\OwnerOrderResource;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class OrderController extends Controller
{
    use ResolvesOwnerBranch;

    public function __construct(
        private readonly OrderStateMachine $orders,
        private readonly RestaurantAccess $access,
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
        ]);

        $branchIds = $branch === 'all'
            ? $this->access->branchesFor($this->user($request))->pluck('id')
            : collect([$this->branchFor($request, $branch)->id]);

        $sort = $validated['sort'] ?? '-placed_at';
        $column = ltrim($sort, '-');

        $orders = Order::query()
            ->whereIn('branch_id', $branchIds)
            ->when(isset($validated['status']), fn ($q) => $q->where('status', $validated['status']))
            ->with(['items', 'customer', 'address', 'deliveries.driver.user', 'deliveries.driver.activeVehicle'])
            ->orderBy($column, str_starts_with($sort, '-') ? 'desc' : 'asc')
            ->paginate(min((int) ($validated['per_page'] ?? 25), 100));

        $orders->setCollection(
            $orders->getCollection()->map(fn (Order $o): array => OwnerOrderResource::make($o))
        );

        return ApiResponse::paginated($orders, ['scope' => $branch]);
    }

    public function show(Request $request, string $order): JsonResponse
    {
        return ApiResponse::data(OwnerOrderResource::make($this->orderFor($request, $order), detailed: true));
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
                array_map(fn ($s) => $s->value, array_filter(
                    OrderStatus::cases(),
                    fn (OrderStatus $s): bool => $s->isKitchenOwned() || $s === OrderStatus::Cancelled,
                ))
            )],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $model = $this->orderFor($request, $order);
        $target = OrderStatus::from($validated['to_status']);

        if ($target === OrderStatus::Cancelled) {
            $reason = trim((string) ($validated['reason'] ?? ''));

            if ($reason === '') {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'reason' => ['A reason is required to cancel an order.'],
                ]);
            }

            $updated = $this->orders->transition($model, $target, $this->user($request), $reason);
        } else {
            $updated = $this->orders->kitchenTransition($model, $target, $this->user($request));
        }

        return ApiResponse::data(OwnerOrderResource::make(
            $updated->load(['items', 'customer', 'address', 'deliveries.driver.user', 'deliveries.driver.activeVehicle']),
            detailed: true,
        ));
    }

    private function orderFor(Request $request, string $publicId): Order
    {
        $order = Order::where('public_id', $publicId)
            ->with(['items.modifiers', 'customer', 'address', 'branch', 'deliveries.driver.user', 'deliveries.driver.activeVehicle'])
            ->first();

        if ($order === null || ! $this->access->canAccessBranch($this->user($request), $order->branch)) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return $order;
    }
}
