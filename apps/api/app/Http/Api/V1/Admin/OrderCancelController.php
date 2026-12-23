<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Orders\OrderStateMachine;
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
use App\Models\SettlementAdjustment;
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

    public function __construct(
        private readonly OrderStateMachine $machine,
        private readonly AuditLogger $audit,
    ) {}

    public function store(Request $request, string $order): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportRefund);
        $validated = $request->validate([
            'reason_code' => ['required', Rule::in(self::REASONS)],
            'who_pays' => ['required', Rule::in(['tastylife', 'restaurant', 'driver'])],
            'note' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $model = $this->inAdminCities(Order::query(), 'branch.city_id')->where('public_id', $order)
            ->with(['branch.restaurant', 'delivery.driver'])
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        if (! $model->status->canTransitionTo(OrderStatus::Cancelled)) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['order' => [__('This order can no longer be cancelled.')]]);
        }

        $total = (int) $model->getAttribute('total_centimes');
        $currency = (string) ($model->getAttribute('currency') ?? 'CDF');
        $limit = (int) (config('support.chat.refund_limit_minor')[$currency] ?? 0);
        if ($model->getAttribute('paid_at') !== null && $total > $limit && ! $request->user()->hasPermissionTo(Permission::AdminFinanceManage->value)) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'order' => [__('This payment is above your limit. Ask finance to give it back.')],
                'limit_minor' => $limit,
                'currency' => $currency,
            ]);
        }

        $driver = $model->getRelationValue('delivery')?->getRelationValue('driver');
        if ($validated['who_pays'] === 'driver' && $driver === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['who_pays' => [__('No driver has this order. Choose the restaurant or TastyLife.')]]);
        }

        $note = trim($validated['note']);
        $code = CancellationReason::from($validated['reason_code']);

        $cancelled = DB::transaction(function () use ($model, $request, $note, $code, $validated, $total, $currency, $driver): Order {
            $done = $this->machine->transition($model, OrderStatus::Cancelled, $request->user(), $note, $code,
                fn (Order $locked): bool => $locked->status->canTransitionTo(OrderStatus::Cancelled));

            // Who pays: a charge on the next statement, for the whole order.
            if ($validated['who_pays'] !== 'tastylife' && $total > 0) {
                $restaurant = $model->getRelationValue('branch')?->getRelationValue('restaurant');
                SettlementAdjustment::create([
                    'party_type' => $validated['who_pays'],
                    'restaurant_id' => $validated['who_pays'] === 'restaurant' ? $restaurant?->getKey() : null,
                    'driver_id' => $validated['who_pays'] === 'driver' ? $driver?->getKey() : null,
                    'currency' => $currency,
                    'amount_minor' => -$total,
                    'reason_code' => 'penalty',
                    'note' => mb_substr(__('Order :reference cancelled: :note', ['reference' => (string) $model->getAttribute('reference'), 'note' => $note]), 0, 500),
                    'created_by' => $request->user()->getKey(),
                ]);
            }

            return $done;
        });

        $this->audit->record('order.cancelled_by_staff', $cancelled, $request->user(), $note, null, [
            'reason_code' => $code->value,
            'who_pays' => $validated['who_pays'],
            'amount_minor' => $total,
            'currency' => $currency,
        ]);

        return ApiResponse::data([
            'id' => (string) $cancelled->getAttribute('public_id'),
            'status' => $cancelled->status->value,
            'who_pays' => $validated['who_pays'],
            'refunded_automatically' => $cancelled->getAttribute('paid_at') !== null,
        ]);
    }
}
