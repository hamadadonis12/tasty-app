<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Dispatch\DispatchService;
use App\Application\Orders\AdminOrderSearch;
use App\Domain\Accounts\Permission;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Resources\DeliveryProofPresenter;
use App\Http\Api\V1\Resources\OrderMoney;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Jobs\DispatchReadyOrder;
use App\Models\Delivery;
use App\Models\DeliveryFailure;
use App\Models\DeliveryZone;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\OrderItem;
use App\Models\Restaurant;
use App\Models\RiskFlag;
use App\Models\User;
use App\Support\Security\ContactMask;
use App\Support\SystemText;
use Illuminate\Database\Eloquent\Model;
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
    use LimitsToAdminCities, RequiresPermission;

    public function __construct(
        private readonly DispatchService $dispatch,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Find any order (audit NF-135).
     *
     * Support used to be able to see an order only if it was waiting for a
     * driver or among the latest deliveries. A customer calling about last
     * Tuesday's order could not be helped. `q` matches the reference, the
     * customer's name, or their phone number written the way people write it.
     */
    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminOrderView);

        $filters = $request->validate(AdminOrderSearch::rules() + [
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        // Shared with the orders download (G-129): the file holds what the page shows.
        // Only the administrator's cities (tracker B1).
        $query = $this->inAdminCities(app(AdminOrderSearch::class)->query($filters), 'branch.city_id')->with(['branch.restaurant', 'branch.deliveryZone', 'customer', 'delivery.driver.user', 'delivery.driver.fleetPartner', 'deliveries.driver.user', 'deliveries.driver.fleetPartner', 'payments'])->withCount('items');

        $orders = $query->orderByDesc('id')->paginate(min((int) $request->integer('per_page', 25), 100));

        $rows = [];
        foreach ($orders->items() as $row) {
            /** @var Order $row */
            $rows[] = self::row($row);
        }

        return ApiResponse::paginated($orders->setCollection(collect($rows)));
    }

    /**
     * How many orders are in each of the orders page's views, with the
     * page's other filters applied, and the zones and restaurants its
     * filters offer (portal redesign, Dec 2026).
     */
    public function views(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminOrderView);

        $filters = $request->validate(AdminOrderSearch::rules());
        unset($filters['view']);
        $search = app(AdminOrderSearch::class);
        $count = function (?string $view) use ($search, $filters): int {
            $query = $this->inAdminCities($search->query($filters), 'branch.city_id');
            if ($view !== null) {
                AdminOrderSearch::view($query, $view);
            }

            return $query->count();
        };

        $counts = ['all' => $count(null)];
        foreach (AdminOrderSearch::VIEWS as $view) {
            $counts[$view] = $count($view);
        }

        return ApiResponse::data([
            'counts' => $counts,
            'zones' => $this->inAdminCities(DeliveryZone::query(), 'city_id')->where('active', true)->orderBy('name')
                ->get(['public_id', 'name'])->map(fn ($z): array => ['id' => (string) $z->public_id, 'name' => (string) $z->name])->values()->all(),
            'restaurants' => $this->inAdminCities(Restaurant::query(), 'city_id')->orderBy('name')->limit(300)
                ->get(['public_id', 'name'])->map(fn ($r): array => ['id' => (string) $r->public_id, 'name' => (string) $r->name])->values()->all(),
        ]);
    }

    /**
     * One order, everything support needs to answer a customer: what was in
     * it, where it stands, who moved it and why it was cancelled (NF-135).
     */
    public function show(Request $request, string $order): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminOrderView);

        /** @var Order $model */
        $model = $this->inAdminCities(Order::where('public_id', $order), 'branch.city_id')
            ->with(['branch.restaurant', 'customer', 'items.modifiers', 'events', 'deliveries.driver.user', 'deliveries.handoverCode'])
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        /** @var iterable<OrderEvent> $events */
        $events = $model->getRelationValue('events');
        /** @var iterable<OrderItem> $items */
        $items = $model->getRelationValue('items');
        /** @var iterable<Delivery> $deliveries */
        $deliveries = $model->getRelationValue('deliveries');
        /** @var Model|null $customer */
        $customer = $model->getRelationValue('customer');

        $actorIds = [];
        foreach ($events as $e) {
            if ($e->getAttribute('actor_type') === 'user' && self::actingLogin($e) !== null) {
                $actorIds[] = self::actingLogin($e);
            }
        }
        $userNames = User::query()->whereIn('id', array_unique($actorIds))->pluck('name', 'id')->all();

        $lines = [];
        foreach ($items as $item) {
            $modifiers = [];
            /** @var iterable<Model> $chosen */
            $chosen = $item->getRelationValue('modifiers');
            foreach ($chosen as $m) {
                $modifiers[] = [
                    'name' => $m->getAttribute('name'),
                    'price_delta_centimes' => $m->getAttribute('price_delta_centimes'),
                ];
            }
            $lines[] = [
                'name' => $item->getAttribute('name'),
                'quantity' => $item->getAttribute('quantity'),
                'unit_price_centimes' => $item->getAttribute('unit_price_centimes'),
                'line_total_centimes' => $item->getAttribute('line_total_centimes'),
                'notes' => $item->getAttribute('notes'),
                'modifiers' => $modifiers,
            ];
        }

        // Who moved it, in order: the answer to "who cancelled this?".
        $history = [];
        foreach ($events as $e) {
            $by = $e->getAttribute('actor_type');
            $history[] = [
                'from' => $e->getAttribute('from_status'),
                'to' => $e->getAttribute('to_status'),
                'by' => $by,
                'by_name' => $by === 'user' ? ($userNames[(int) self::actingLogin($e)] ?? null) : null,
                'reason' => SystemText::render($e->getAttribute('reason')),
                'occurred_at' => self::iso($e->getAttribute('occurred_at')),
            ];
        }

        $runs = [];
        foreach ($deliveries as $d) {
            /** @var DeliveryStage $stage */
            $stage = $d->getAttribute('stage');
            $driver = $d->getRelationValue('driver');
            $runs[] = [
                'id' => $d->getAttribute('public_id'),
                'stage' => $stage->value,
                'stage_label' => $stage->label(),
                'driver' => $driver instanceof Model ? $driver->getRelationValue('user')?->getAttribute('name') : null,
                // The hand-over photo (feature #41): whether there is one; the
                // console opens it through the audited proof-photo route.
                'proof' => DeliveryProofPresenter::make($d, signedLink: false),
                // When the driver entered the customer's handover code and it
                // matched: the answer to "it never arrived" (QA D7).
                'code_confirmed_at' => self::iso($d->getRelationValue('handoverCode')?->getAttribute('verified_at')),
                'delivered_at' => self::iso($d->getAttribute('delivered_at')),
            ];
        }

        $code = $model->getAttribute('cancellation_code');

        return ApiResponse::data([
            ...self::row($model),
            'customer' => $customer === null ? null : [
                'name' => $customer->getAttribute('name'),
                // Masked ("••••••••4567"); in full only through "Show number"
                // (ContactRevealController), which is audited.
                'phone' => ContactMask::phone($customer->getAttribute('phone')),
            ],
            'delivery_area' => $model->dropoffArea(),
            'payment_state' => $model->paymentState(),
            // Chosen at checkout (CA-14); a mobile-money order waits for its
            // payment until payment_due_at (RM-21).
            'payment_method' => $model->paymentMethod()->value,
            'payment_due_at' => $model->getAttribute('payment_due_at')?->toIso8601String(),
            'paid_at' => $model->getAttribute('paid_at')?->toIso8601String(),
            'subtotal_centimes' => $model->getAttribute('subtotal_centimes'),
            'delivery_fee_centimes' => $model->getAttribute('delivery_fee_centimes'),
            'small_order_fee_centimes' => (int) $model->getAttribute('small_order_fee_centimes'),
            // The busy-time delivery fee and the driver's part of it (tracker G-124).
            'busy_fee_centimes' => (int) $model->getAttribute('busy_fee_centimes'),
            'busy_fee_driver_share_centimes' => (int) $model->getAttribute('busy_fee_driver_share_centimes'),
            'busy_fee_rule_id' => $model->getAttribute('busy_fee_rule_id'),
            'tax' => OrderMoney::tax($model),
            'fulfilment' => $model->getAttribute('fulfilment') ?? 'delivery',
            // Items taken off after ordering, and refunds they owe (G-131).
            'adjustments' => OrderMoney::adjustments($model),
            // Refunds and points given back on its reported problems (QA D1, D8).
            'refunds' => OrderMoney::refunds($model, forRestaurant: true),
            'discount' => OrderMoney::discount($model),
            'delivery_failures' => DeliveryFailure::query()->where('order_id', $model->getKey())
                ->with(['order.branch.restaurant', 'order.customer', 'driver.user', 'resolver'])->orderBy('id')->get()
                ->map(fn (DeliveryFailure $f): array => DeliveryFailureController::present($f))->values()->all(),
            // Risk review (G-118).
            'on_risk_hold' => $model->isOnRiskHold(),
            'risk_flags' => RiskFlag::query()->where('status', 'open')
                ->where(fn ($q) => $q->where('order_id', $model->getKey())->orWhere('customer_id', $model->getAttribute('customer_id')))
                ->get(['public_id', 'rule', 'details'])
                ->map(fn (RiskFlag $f): array => ['id' => $f->public_id, 'rule' => $f->rule, 'details' => $f->details])
                ->values()->all(),
            'delivered_at' => self::iso($model->getAttribute('delivered_at')),
            'cancelled_at' => self::iso($model->getAttribute('cancelled_at')),
            // The driver's tip (tracker #54): not part of the total, all the
            // driver's; collected in cash with a checkout tip on a cash order.
            'tip_centimes' => (int) $model->getAttribute('tip_centimes'),
            'tip_source' => $model->getAttribute('tip_source'),
            'tip_added_at' => self::iso($model->getAttribute('tip_added_at')),
            'leave_at_door' => (bool) $model->getAttribute('leave_at_door'),
            'released_at' => self::iso($model->getAttribute('released_at')),
            'cash_collected_centimes' => $model->getAttribute('cash_collected_centimes'),
            'cash_collected_at' => self::iso($model->getAttribute('cash_collected_at')),
            'cancellation_reason' => SystemText::render($model->getAttribute('cancellation_reason')),
            'cancellation_code' => $code,
            'cancellation_message' => $code === null
                ? null
                : (CancellationReason::tryFrom((string) $code) ?? CancellationReason::Operations)->message(),
            'items' => $lines,
            'events' => $history,
            'deliveries' => $runs,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(Order $order): array
    {
        $branch = $order->getRelationValue('branch');
        $customer = $order->getRelationValue('customer');
        $restaurant = $branch instanceof Model ? $branch->getRelationValue('restaurant') : null;

        return [
            'id' => $order->getAttribute('public_id'),
            'reference' => $order->getAttribute('reference'),
            'status' => $order->status->value,
            // The shared status words (report P9, R8).
            'status_label' => $order->status->labelWith($order->relationLoaded('delivery') ? $order->getRelationValue('delivery')?->getAttribute('stage') : null),
            'restaurant' => $restaurant instanceof Model ? $restaurant->getAttribute('name') : null,
            'branch' => $branch instanceof Model ? $branch->getAttribute('name') : null,
            'customer_name' => $customer instanceof Model ? $customer->getAttribute('name') : null,
            'item_count' => (int) ($order->getAttribute('items_count') ?? $order->items()->count()),
            'total_centimes' => $order->getAttribute('total_centimes'),
            'currency' => $order->getAttribute('currency') ?? 'CDF',
            'placed_at' => self::iso($order->getAttribute('created_at')),
            // Ordered for later (G-124): the time the customer chose.
            'scheduled_for' => self::iso($order->getAttribute('scheduled_for')),
            // Spread, not "+", so the API document can see these fields.
            ...self::listExtras($order),
        ];
    }

    /**
     * What the orders list of the portal redesign shows beside each order:
     * the zone, the driver and their company, how far along it is, and
     * what is wrong with it if anything (late, no driver, refund).
     *
     * @return array{zone: string|null, payment_method: string|null, stage: string|null, progress: int, driver: array{name: string|null, company: string|null}|null, flag: array<string, mixed>|null}
     */
    private static function listExtras(Order $order): array
    {
        $branch = $order->relationLoaded('branch') ? $order->getRelationValue('branch') : null;
        $delivery = $order->relationLoaded('delivery') ? $order->getRelationValue('delivery') : null;
        // A finished order: the delivery that brought it, for its driver.
        $done = $delivery === null && $order->relationLoaded('deliveries')
            ? $order->getRelationValue('deliveries')->filter(fn (Delivery $d): bool => $d->stage === DeliveryStage::Delivered)->sortByDesc('id')->first()
            : null;
        $driver = ($delivery ?? $done)?->getRelationValue('driver');
        $stage = $delivery instanceof Delivery ? $delivery->stage : null;
        $now = now();

        $name = $driver?->user?->name;
        $parts = $name === null ? [] : (preg_split('/\s+/', trim((string) $name)) ?: []);
        // "Jean M.": a first name and an initial, as on the design.
        $short = $parts === [] ? null : $parts[0].(isset($parts[1]) ? ' '.mb_substr($parts[1], 0, 1).'.' : '');

        $flag = null;
        if (in_array($order->status->value, AdminOrderSearch::LIVE, true) && $delivery instanceof Delivery) {
            if ($stage === DeliveryStage::OfferPending && $delivery->created_at !== null
                && $delivery->created_at->lt($now->copy()->subMinutes(AdminOrderSearch::NO_DRIVER_AFTER_MINUTES))) {
                $flag = ['kind' => 'no_driver', 'minutes' => (int) $delivery->created_at->diffInMinutes($now, true)];
            } elseif ($delivery->dropoff_eta_at !== null && $delivery->dropoff_eta_at->lt($now->copy()->subMinutes(10))) {
                $flag = ['kind' => 'late', 'minutes' => (int) $delivery->dropoff_eta_at->copy()->addMinutes(10)->diffInMinutes($now, true)];
            }
        }
        $refund = $order->relationLoaded('payments')
            ? $order->getRelationValue('payments')->first(fn ($p) => $p->getAttribute('refund_required_at') !== null)
            : null;
        if ($flag === null && $refund !== null) {
            $flag = ['kind' => 'refund', 'amount_minor' => (int) $refund->getAttribute('amount_centimes'), 'refunded' => $refund->getAttribute('refunded_at') !== null];
        }

        return [
            'zone' => $branch?->deliveryZone?->name,
            'payment_method' => $order->getRawOriginal('payment_method'),
            'stage' => $stage?->value,
            'progress' => self::progress($order->status->value, $stage?->value),
            'driver' => $driver === null ? null : [
                'name' => $short,
                'company' => $driver->fleetPartner?->name,
            ],
            'flag' => $flag,
        ];
    }

    /** How far along an order is, 0 to 100, for the list's progress bar. */
    private static function progress(string $status, ?string $stage): int
    {
        return match ($status) {
            'scheduled' => 0,
            'placed' => 8,
            'accepted' => 20,
            'preparing' => 35,
            'ready' => 50,
            'dispatched', 'picked_up' => match ($stage) {
                'offerPending' => 50,
                'assigned', 'toRestaurant' => 58,
                'atRestaurant' => 66,
                'pickedUp' => 75,
                'toCustomer' => 82,
                'arrived', 'handover' => 92,
                default => $status === 'picked_up' ? 78 : 58,
            },
            default => 100,
        };
    }

    private static function iso(mixed $value): ?string
    {
        return $value instanceof \DateTimeInterface ? $value->format(\DateTimeInterface::ATOM) : null;
    }

    /**
     * Orders the kitchen has finished that no driver is carrying.
     */
    public function awaitingDispatch(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminOrderView);

        $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);

        $orders = $this->inAdminCities(Order::query(), 'branch.city_id')
            /*
             * Ready orders, and orders whose delivery was reassigned and that
             * nobody has taken since (audit NF-034). A reassigned order stays
             * dispatched or picked up, so a queue of ready orders alone lost
             * exactly the ones an operator had just touched.
             */
            ->whereIn('status', [OrderStatus::Ready->value, OrderStatus::Dispatched->value, OrderStatus::PickedUp->value])
            // A pickup waits for its customer, not for a driver (G-131).
            ->where('fulfilment', 'delivery')
            // A failed delivery is worked from its own queue (G-131).
            ->whereNull('delivery_failed_at')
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
                ->where(fn ($r) => $r->where('status', OrderStatus::Ready->value)->whereDoesntHave('delivery'))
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
            // From when the food became ready (audit NF-031), not from the
            // order's last change, which any later edit moved forward.
            'ready_for_seconds' => ($since = $order->ready_at ?? $order->updated_at) === null
                ? null
                : (int) $since->diffInSeconds(now()),
            // Waiting for a risk review rather than for a driver (G-118).
            'on_risk_hold' => $order->isOnRiskHold(),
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

        $model = $this->inAdminCities(Order::where('public_id', $order), 'branch.city_id')
            ->with('delivery')
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        /** @var Delivery|null $current */
        $current = $model->delivery;

        // A ready order, or one whose reassigned delivery nobody has taken
        // (audit NF-034).
        $reassignedAndWaiting = in_array($model->status, [OrderStatus::Dispatched, OrderStatus::PickedUp], true)
            && $current !== null
            && DispatchReadyOrder::isStarved($current);

        if ($model->status !== OrderStatus::Ready && ! $reassignedAndWaiting) {
            throw DomainException::of(ErrorCode::InvalidStageTransition, [
                'hint' => __('Only a ready order can be dispatched. This one is :status.', ['status' => $model->status->value]),
            ]);
        }

        if ($current !== null && ! DispatchReadyOrder::isStarved($current)) {
            throw DomainException::of(ErrorCode::InvalidStageTransition, [
                'hint' => __('This order already has a delivery that a driver is taking or being offered.'),
            ]);
        }

        // The customer collects it (G-131).
        if ($model->isPickup()) {
            throw DomainException::of(ErrorCode::InvalidStageTransition, [
                'hint' => __('The customer collects this order. No driver is needed.'),
            ]);
        }

        // Held for a risk review (G-118): released on purpose, not around.
        if ($model->isOnRiskHold()) {
            throw DomainException::of(ErrorCode::InvalidStageTransition, [
                'hint' => __('This order is on hold for a risk review. Release the hold first.'),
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

        /*
         * Said as it is (audit N-07): "dispatched" used to come back, and be
         * audited, even when no driver was asked - and the offer count
         * included old expired and declined offers.
         */
        $live = $delivery->offers()->where('status', 'offered')->where('expires_at', '>', now())->count();

        $this->audit->record(
            $live > 0 ? 'order.dispatched' : 'order.dispatch_no_driver',
            subject: $delivery,
            actor: $request->user(),
            after: ['drivers_asked' => $live],
        );

        /** @var DeliveryStage $stage */
        $stage = $delivery->stage;

        return ApiResponse::data([
            'delivery_id' => $delivery->public_id,
            'stage' => $stage->value,
            'stage_label' => $stage->label(),
            'offers' => $live,
            'drivers_asked' => $live,
            'message' => $live > 0
                ? __('A driver is being asked to take this order.')
                : __('No driver is available right now. The order keeps being offered automatically.'),
        ], status: $live > 0 ? 201 : 202);
    }

    /**
     * The login that moved the order (audit NF-056). A row written by the
     * previous release during a deploy has only actor_id, which for a "user"
     * row is that same login.
     */
    private static function actingLogin(Model $event): ?int
    {
        $id = $event->getAttribute('actor_user_id') ?? ($event->getAttribute('actor_type') === 'user' ? $event->getAttribute('actor_id') : null);

        return $id === null ? null : (int) $id;
    }
}
