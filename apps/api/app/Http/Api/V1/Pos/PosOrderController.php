<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Pos;

use App\Application\Integrations\PosConnections;
use App\Application\Integrations\PosOrders;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * POS API: the location's orders (docs/integrations/pos-api.md, "Orders").
 *
 * Every write is safe to retry with an `Idempotency-Key`, and repeating a
 * change that already happened (accepting an accepted order) answers with
 * the order as it is, not an error.
 */
#[Group('POS integration')]
final class PosOrderController extends Controller
{
    use ResolvesPosConnection;

    public function __construct(private readonly PosOrders $orders, private readonly PosConnections $connections) {}

    /**
     * Orders of the location, most recently changed first.
     *
     * For catching up after the POS was offline: `updated_since` (ISO 8601)
     * returns only orders changed since then.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(array_map(fn (OrderStatus $s): string => $s->value, OrderStatus::cases()))],
            'updated_since' => ['nullable', 'date'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return ApiResponse::data($this->orders->list(
            $this->connection($request),
            $validated['status'] ?? null,
            isset($validated['updated_since']) ? Carbon::parse((string) $validated['updated_since']) : null,
            (int) ($validated['limit'] ?? 50),
        ));
    }

    /** One order, in the same shape as the order.created webhook's `data.order`. */
    public function show(Request $request, string $location, string $order): JsonResponse
    {
        return ApiResponse::data($this->orders->show($this->connection($request), $order));
    }

    /**
     * Accept a new order, with the kitchen's preparation time.
     *
     * `prep_minutes` gives `estimated_ready_at`; `pos_order_id` is the POS's
     * own id (its receipt), sent back in every later event.
     */
    public function accept(Request $request, string $location, string $order): JsonResponse
    {
        $validated = $request->validate([
            'prep_minutes' => ['nullable', 'integer', 'between:1,240'],
            'pos_order_id' => ['nullable', 'string', 'max:100'],
        ]);

        return ApiResponse::data($this->orders->accept($this->connection($request), $order,
            isset($validated['prep_minutes']) ? (int) $validated['prep_minutes'] : null, $validated['pos_order_id'] ?? null));
    }

    /**
     * The kitchen is running late: push the ready time back.
     *
     * `extra_minutes` (1-120) is added to the current estimate (or to now,
     * if it has passed). The customer's arrival time in the app moves with
     * it, and from 5 minutes the customer gets a short notification. Only
     * for an order that is accepted or being prepared (409 otherwise).
     */
    public function delay(Request $request, string $location, string $order): JsonResponse
    {
        $validated = $request->validate(['extra_minutes' => ['required', 'integer', 'between:1,120']]);

        return ApiResponse::data($this->orders->delay($this->connection($request), $order, (int) $validated['extra_minutes']));
    }

    /**
     * Refuse (or cancel) an order, with a reason the customer is told.
     *
     * `reason`: item_unavailable, kitchen_closed, too_busy, customer_asked or
     * other. `note` is for TastyLife's staff only. An order the driver has
     * already collected cannot be cancelled here.
     */
    public function reject(Request $request, string $location, string $order): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', Rule::in(CancellationReason::restaurantChoices())],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        return ApiResponse::data($this->orders->reject($this->connection($request), $order, (string) $validated['reason'], $validated['note'] ?? null));
    }

    /**
     * Move an order: preparing, ready, or picked_up.
     *
     * The stages in between are taken too (preparing on a new order accepts
     * it). `picked_up` is for a pickup order collected at the counter; a
     * driver confirms their own pickup.
     */
    public function status(Request $request, string $location, string $order): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(PosOrders::STATUSES)],
            'pos_order_id' => ['nullable', 'string', 'max:100'],
        ]);

        return ApiResponse::data($this->orders->status($this->connection($request), $order, (string) $validated['status'], $validated['pos_order_id'] ?? null));
    }

    /**
     * Sandbox only: a test order for this location, sent to the POS as
     * `order.created` like a real one.
     *
     * Lets a POS developer try accept, refuse, preparing, ready and picked up
     * without asking TastyLife for an order. `fulfilment` is `delivery`
     * (default) or `pickup`. A production location answers 422. The order is
     * made up: no kitchen, customer or driver ever sees it.
     */
    public function simulate(Request $request, string $location): JsonResponse
    {
        $validated = $request->validate(['fulfilment' => ['nullable', Rule::in(['delivery', 'pickup'])]]);
        $link = $this->connections->simulateOrder($this->connection($request), null, (string) ($validated['fulfilment'] ?? 'delivery'));

        return ApiResponse::data($link->sandbox_payload, status: 201);
    }
}
