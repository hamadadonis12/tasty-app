<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Orders\OrderStateMachine;
use App\Application\Settings\PlatformRules;
use App\Application\Wallet\WalletAdjustments;
use App\Domain\Accounts\Permission;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderCancelRequest;
use App\Models\SettlementAdjustment;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Cancel and refund from the order page (portal redesign, Dec 2026).
 *
 * The order is cancelled with a reason the customer reads; a paid order is
 * refunded by the same automatic refund every cancellation gets. Who pays is
 * recorded: the restaurant or the driver side get a charge on their next
 * statement, TastyLife pays nothing extra on paper. Above the support refund
 * limit only someone with the finance permission may do it, as for support
 * refunds. Always with a note, audited, and safe to retry.
 */
final class OrderCancelController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    /** The reasons staff may give, as the customer reads them. */
    public const REASONS = ['operations', 'item_unavailable', 'kitchen_closed', 'too_busy', 'customer_asked', 'no_driver'];

    /**
     * Reasons for giving part of the money back on a delivered order, where
     * "the kitchen closed" makes no sense (Jan 2027 staging check).
     */
    public const PART_REASONS = ['item_missing', 'wrong_item', 'food_quality', 'arrived_late', 'goodwill'];

    public function __construct(
        private readonly OrderStateMachine $machine,
        private readonly AuditLogger $audit,
    ) {}

    public function store(Request $request, string $order): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportRefund);
        $validated = $request->validate([
            'reason_code' => ['required', Rule::in($request->input('how_much') === 'part' ? [...self::REASONS, ...self::PART_REASONS] : self::REASONS)],
            'who_pays' => ['required', Rule::in(['tastylife', 'restaurant', 'driver'])],
            'note' => ['required', 'string', 'min:5', 'max:500'],
            // Whole order (cancelled, the payment goes back the way it came)
            // or part of it (to the TastyLife wallet; the order stays).
            'how_much' => ['nullable', Rule::in(['whole', 'part'])],
            'amount_minor' => ['required_if:how_much,part', 'nullable', 'integer', 'min:1'],
        ]);

        $model = $this->inAdminCities(Order::query(), 'branch.city_id')->where('public_id', $order)
            ->with(['branch.restaurant', 'delivery.driver', 'customer'])
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        if (($validated['how_much'] ?? 'whole') === 'part') {
            return $this->part($request, $model, $validated);
        }

        if (! $model->status->canTransitionTo(OrderStatus::Cancelled)) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['order' => [__('This order can no longer be cancelled.')]]);
        }

        $total = (int) $model->getAttribute('total_centimes');
        $currency = (string) ($model->getAttribute('currency') ?? 'CDF');

        $driver = $model->getRelationValue('delivery')?->getRelationValue('driver');
        if ($validated['who_pays'] === 'driver' && $driver === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['who_pays' => [__('No driver has this order. Choose the restaurant or TastyLife.')]]);
        }

        $note = trim($validated['note']);

        // Above the limit, without the finance permission: a second
        // administrator approves it from the Refunds page (portal redesign).
        if ($this->needsApproval($model, $request->user())) {
            if (OrderCancelRequest::query()->where('order_id', $model->getKey())->where('status', 'pending')->exists()) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['order' => [__('A cancel and refund for this order is already waiting for approval.')]]);
            }
            $pending = OrderCancelRequest::create([
                'order_id' => $model->getKey(),
                'requested_by' => $request->user()->getKey(),
                'reason_code' => $validated['reason_code'],
                'who_pays' => $validated['who_pays'],
                'note' => $note,
                'amount_minor' => $total,
                'currency' => $currency,
            ]);
            $this->audit->record('order.cancel_requested', $model, $request->user(), $note, null, [
                'request' => $pending->public_id, 'who_pays' => $validated['who_pays'], 'amount_minor' => $total, 'currency' => $currency,
            ]);

            return ApiResponse::data([
                'id' => (string) $model->getAttribute('public_id'),
                'status' => $model->status->value,
                'pending_approval' => true,
                'request_id' => $pending->public_id,
            ], status: 202);
        }

        $cancelled = $this->cancelNow($model, $request->user(), CancellationReason::from($validated['reason_code']), $validated['who_pays'], $note, $driver);

        return ApiResponse::data([
            'id' => (string) $cancelled->getAttribute('public_id'),
            'status' => $cancelled->status->value,
            'who_pays' => $validated['who_pays'],
            'refunded_automatically' => $cancelled->getAttribute('paid_at') !== null,
            'pending_approval' => false,
        ]);
    }

    /** The limit above which a paid order's cancel needs someone with the finance permission. */
    public static function limitFor(string $currency): int
    {
        return app(PlatformRules::class)->refundLimit($currency);
    }

    private function needsApproval(Order $order, User $user): bool
    {
        $currency = (string) ($order->getAttribute('currency') ?? 'CDF');

        return $order->getAttribute('paid_at') !== null
            && (int) $order->getAttribute('total_centimes') > self::limitFor($currency)
            && ! $user->hasPermissionTo(Permission::AdminFinanceManage->value);
    }

    /**
     * Cancels waiting for approval, oldest first (the Refunds page).
     */
    public function requests(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $status = $request->validate(['status' => ['nullable', Rule::in(['pending', 'approved', 'rejected'])]])['status'] ?? 'pending';

        $rows = OrderCancelRequest::query()
            ->whereIn('order_id', $this->inAdminCities(Order::query(), 'branch.city_id')->select('id'))
            ->where('status', $status)
            ->with(['order.branch.restaurant', 'order.customer', 'requester', 'decider'])
            ->orderBy($status === 'pending' ? 'created_at' : 'decided_at', $status === 'pending' ? 'asc' : 'desc')
            ->paginate(50);

        $rows->setCollection($rows->getCollection()->map(fn (OrderCancelRequest $r): array => [
            'id' => $r->public_id,
            'order_id' => $r->order?->public_id,
            'order_reference' => $r->order?->reference,
            'restaurant' => $r->order?->branch?->restaurant?->name,
            'customer' => $r->order?->customer?->name,
            'payment_method' => $r->order?->getRawOriginal('payment_method'),
            'kind' => (string) $r->getAttribute('kind'),
            'reason_code' => $r->getAttribute('reason_code'),
            'who_pays' => $r->getAttribute('who_pays'),
            'note' => $r->getAttribute('note'),
            'amount_minor' => (int) $r->getAttribute('amount_minor'),
            'currency' => $r->getAttribute('currency'),
            'requested_by' => $r->requester?->name,
            'mine' => (int) $r->getAttribute('requested_by') === (int) $request->user()->getKey(),
            'requested_at' => $r->created_at?->toIso8601String(),
            'status' => $r->status,
            'decided_by' => $r->decider?->name,
            'decided_at' => $r->decided_at?->toIso8601String(),
            'decision_note' => $r->getAttribute('decision_note'),
        ]));

        return ApiResponse::paginated($rows);
    }

    /** A second administrator, with the finance permission, approves: the order is cancelled and refunded. */
    public function approve(Request $request, string $cancelRequest): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $pending = $this->pending($cancelRequest, $request->user());
        $model = $pending->order()->with(['branch.restaurant', 'delivery.driver', 'customer'])->firstOrFail();

        if ($pending->getAttribute('kind') === 'part') {
            $driver = $model->getRelationValue('delivery')?->getRelationValue('driver');
            $whoPays = $pending->getAttribute('who_pays') === 'driver' && $driver === null ? 'tastylife' : (string) $pending->getAttribute('who_pays');
            $this->givePart($model, $request->user(), (int) $pending->getAttribute('amount_minor'), $whoPays, (string) $pending->getAttribute('note'), $driver,
                'approved-'.$pending->public_id, $pending);
            $pending->update(['status' => 'approved', 'decided_by' => $request->user()->getKey(), 'decided_at' => now()]);

            return ApiResponse::data(['id' => $pending->public_id, 'status' => 'approved', 'order_status' => $model->status->value]);
        }

        if (! $model->status->canTransitionTo(OrderStatus::Cancelled)) {
            $pending->update(['status' => 'rejected', 'decided_by' => $request->user()->getKey(), 'decided_at' => now(), 'decision_note' => __('The order could no longer be cancelled.')]);
            throw DomainException::of(ErrorCode::ValidationFailed, ['order' => [__('This order can no longer be cancelled.')]]);
        }

        $driver = $model->getRelationValue('delivery')?->getRelationValue('driver');
        $whoPays = $pending->getAttribute('who_pays') === 'driver' && $driver === null ? 'tastylife' : (string) $pending->getAttribute('who_pays');
        $cancelled = $this->cancelNow($model, $request->user(), CancellationReason::from((string) $pending->getAttribute('reason_code')), $whoPays, (string) $pending->getAttribute('note'), $driver, $pending);

        $pending->update(['status' => 'approved', 'decided_by' => $request->user()->getKey(), 'decided_at' => now()]);

        return ApiResponse::data(['id' => $pending->public_id, 'status' => 'approved', 'order_status' => $cancelled->status->value]);
    }

    public function reject(Request $request, string $cancelRequest): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $note = trim((string) $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']])['note']);
        $pending = $this->pending($cancelRequest, $request->user());

        $pending->update(['status' => 'rejected', 'decided_by' => $request->user()->getKey(), 'decided_at' => now(), 'decision_note' => $note]);
        $this->audit->record('order.cancel_rejected', $pending->order, $request->user(), $note, null, ['request' => $pending->public_id]);

        return ApiResponse::data(['id' => $pending->public_id, 'status' => 'rejected']);
    }

    /** A waiting request in this administrator's cities, never their own. */
    private function pending(string $id, User $user): OrderCancelRequest
    {
        $pending = OrderCancelRequest::query()->where('public_id', $id)->where('status', 'pending')
            ->whereIn('order_id', $this->inAdminCities(Order::query(), 'branch.city_id')->select('id'))
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        if ((int) $pending->getAttribute('requested_by') === (int) $user->getKey()) {
            throw DomainException::of(ErrorCode::Forbidden, ['request' => [__('Someone else must approve a cancel you asked for.')]]);
        }

        return $pending;
    }

    private function cancelNow(Order $model, User $actor, CancellationReason $code, string $whoPays, string $note, mixed $driver, ?OrderCancelRequest $approved = null): Order
    {
        $total = (int) $model->getAttribute('total_centimes');
        $currency = (string) ($model->getAttribute('currency') ?? 'CDF');

        $cancelled = DB::transaction(function () use ($model, $actor, $note, $code, $whoPays, $total, $currency, $driver): Order {
            $done = $this->machine->transition($model, OrderStatus::Cancelled, $actor, $note, $code,
                fn (Order $locked): bool => $locked->status->canTransitionTo(OrderStatus::Cancelled));

            // Who pays: a charge on the next statement, for the whole order.
            if ($whoPays !== 'tastylife' && $total > 0) {
                $restaurant = $model->getRelationValue('branch')?->getRelationValue('restaurant');
                SettlementAdjustment::create([
                    'party_type' => $whoPays,
                    'restaurant_id' => $whoPays === 'restaurant' ? $restaurant?->getKey() : null,
                    'driver_id' => $whoPays === 'driver' ? $driver?->getKey() : null,
                    'currency' => $currency,
                    'amount_minor' => -$total,
                    'reason_code' => 'penalty',
                    'order_id' => $model->getKey(),
                    'note' => mb_substr(__('Order :reference cancelled: :note', ['reference' => (string) $model->getAttribute('reference'), 'note' => $note]), 0, 500),
                    'created_by' => $actor->getKey(),
                ]);
            }

            return $done;
        });

        $this->audit->record('order.cancelled_by_staff', $cancelled, $actor, $note, null, array_filter([
            'reason_code' => $code->value,
            'who_pays' => $whoPays,
            'amount_minor' => $total,
            'currency' => $currency,
            'approved_request' => $approved?->public_id,
            'requested_by' => $approved?->getAttribute('requested_by'),
        ], fn ($v) => $v !== null));

        return $cancelled;
    }

    /**
     * Part of an order back to the customer's TastyLife wallet: mobile money
     * takes back whole payments only. The order is not cancelled. Never more,
     * with earlier parts, than the order's total; above the limit, without
     * the finance permission, a second admin approves (as a whole cancel).
     *
     * @param  array<string, mixed>  $validated
     */
    private function part(Request $request, Order $model, array $validated): JsonResponse
    {
        $amount = (int) $validated['amount_minor'];
        $total = (int) $model->getAttribute('total_centimes');
        $currency = (string) ($model->getAttribute('currency') ?? 'CDF');
        $given = (int) OrderCancelRequest::query()->where('order_id', $model->getKey())->where('kind', 'part')->where('status', 'approved')->sum('amount_minor');
        if ($amount + $given > $total || ($given === 0 && $amount >= $total)) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['amount_minor' => [__('A part must be less than what is left of the order: :left.', ['left' => max(0, $total - $given)])]]);
        }
        if ($model->getRelationValue('customer') === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['order' => [__('This order has no customer account to give money back to.')]]);
        }
        $driver = $model->getRelationValue('delivery')?->getRelationValue('driver');
        if ($validated['who_pays'] === 'driver' && $driver === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['who_pays' => [__('No driver has this order. Choose the restaurant or TastyLife.')]]);
        }
        $note = trim((string) $validated['note']);

        if ($amount > self::limitFor($currency) && ! $request->user()->hasPermissionTo(Permission::AdminFinanceManage->value)) {
            if (OrderCancelRequest::query()->where('order_id', $model->getKey())->where('status', 'pending')->exists()) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['order' => [__('A cancel and refund for this order is already waiting for approval.')]]);
            }
            $pending = OrderCancelRequest::create([
                'order_id' => $model->getKey(), 'requested_by' => $request->user()->getKey(), 'kind' => 'part',
                'reason_code' => $validated['reason_code'], 'who_pays' => $validated['who_pays'], 'note' => $note,
                'amount_minor' => $amount, 'currency' => $currency,
            ]);
            $this->audit->record('order.part_refund_requested', $model, $request->user(), $note, null, [
                'request' => $pending->public_id, 'who_pays' => $validated['who_pays'], 'amount_minor' => $amount, 'currency' => $currency,
            ]);

            return ApiResponse::data(['id' => (string) $model->getAttribute('public_id'), 'status' => $model->status->value, 'pending_approval' => true, 'request_id' => $pending->public_id], status: 202);
        }

        $done = OrderCancelRequest::create([
            'order_id' => $model->getKey(), 'requested_by' => $request->user()->getKey(), 'kind' => 'part',
            'reason_code' => $validated['reason_code'], 'who_pays' => $validated['who_pays'], 'note' => $note,
            'amount_minor' => $amount, 'currency' => $currency, 'status' => 'approved',
            'decided_by' => $request->user()->getKey(), 'decided_at' => now(),
        ]);
        $this->givePart($model, $request->user(), $amount, (string) $validated['who_pays'], $note, $driver, (string) $request->header('Idempotency-Key'), $done);

        return ApiResponse::data([
            'id' => (string) $model->getAttribute('public_id'),
            'status' => $model->status->value,
            'refunded_minor' => $amount,
            'refund_to' => 'wallet',
            'pending_approval' => false,
        ]);
    }

    /** The wallet credit, the charge on whoever pays, and the audit line. */
    private function givePart(Order $model, User $actor, int $amount, string $whoPays, string $note, mixed $driver, string $key, OrderCancelRequest $row): void
    {
        $currency = (string) ($model->getAttribute('currency') ?? 'CDF');
        DB::transaction(function () use ($model, $actor, $amount, $whoPays, $note, $driver, $key, $currency): void {
            app(WalletAdjustments::class)->adjust(
                $model->getRelationValue('customer'),
                $amount,
                mb_substr(__('Part of order :reference given back: :note', ['reference' => (string) $model->getAttribute('reference'), 'note' => $note]), 0, 500),
                $actor,
                'part-refund-'.$model->getKey().'-'.$key,
            );
            if ($whoPays !== 'tastylife') {
                $restaurant = $model->getRelationValue('branch')?->getRelationValue('restaurant');
                SettlementAdjustment::create([
                    'party_type' => $whoPays,
                    'restaurant_id' => $whoPays === 'restaurant' ? $restaurant?->getKey() : null,
                    'driver_id' => $whoPays === 'driver' ? $driver?->getKey() : null,
                    'currency' => $currency,
                    'amount_minor' => -$amount,
                    'reason_code' => 'penalty',
                    'order_id' => $model->getKey(),
                    'note' => mb_substr(__('Part of order :reference given back: :note', ['reference' => (string) $model->getAttribute('reference'), 'note' => $note]), 0, 500),
                    'created_by' => $actor->getKey(),
                ]);
            }
        });
        $this->audit->record('order.part_refunded', $model, $actor, $note, null, [
            'who_pays' => $whoPays, 'amount_minor' => $amount, 'currency' => $currency, 'refund_to' => 'wallet', 'row' => $row->public_id,
        ]);
    }
}
