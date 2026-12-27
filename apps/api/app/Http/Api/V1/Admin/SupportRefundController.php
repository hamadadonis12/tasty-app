<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Payments\PaymentService;
use App\Application\Settings\PlatformRules;
use App\Domain\Accounts\Permission;
use App\Domain\Disputes\MoneyGivenBack;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Support gives a customer's payment back (close-out: live support chat).
 *
 * Within limits: up to support.chat.refund_limit_minor (per currency) with
 * the support refund permission; above it the finance permission is needed
 * as well. The whole payment only (providers take no partial refunds); a
 * smaller gesture is goodwill points. Always with a reason, audited, and
 * safe to retry (Idempotency-Key required).
 */
final class SupportRefundController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    public function __construct(
        private readonly PaymentService $payments,
        private readonly AuditLogger $audit,
    ) {}

    public function store(Request $request, string $order): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportRefund);
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:255'],
            'chat_id' => ['nullable', 'uuid'],
        ]);

        // An order elsewhere is "not found" to an administrator limited to
        // cities (tracker B1; security review).
        $model = $this->inAdminCities(Order::query(), 'branch.city_id')->where('public_id', $order)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        $paid = Payment::query()->where('order_id', $model->id)->where('purpose', Payment::FOR_ORDER)->where('status', 'succeeded')->first();
        $amount = (int) $paid?->getAttribute('amount_centimes');
        $currency = (string) ($paid?->getAttribute('currency') ?? 'CDF');
        $limit = app(PlatformRules::class)->refundLimit($currency);

        if ($amount > $limit && ! $request->user()->hasPermissionTo(Permission::AdminFinanceManage->value)) {
            $this->audit->record('order.support_refund_refused', $model, $request->user(), trim($validated['reason']), null, [
                'amount_minor' => $amount, 'currency' => $currency, 'limit_minor' => $limit,
            ]);

            throw DomainException::of(ErrorCode::ValidationFailed, [
                'order' => [__('This payment is above your limit. Ask finance to give it back.')],
                'limit_minor' => $limit,
                'currency' => $currency,
            ]);
        }

        /*
         * The whole payment goes back, so nothing may have been given back
         * on this order already (security review): a report settled in
         * points, or a refund agreed on a report, plus the full payment
         * came to more than the customer paid. The report's own amount is
         * then what support adjusts, not the payment.
         */
        $already = app(MoneyGivenBack::class)->onOrder((int) $model->getKey());
        if ($already > 0) {
            $this->audit->record('order.support_refund_refused', $model, $request->user(), trim($validated['reason']), null, [
                'amount_minor' => $amount, 'currency' => $currency, 'given_back_minor' => $already,
            ]);

            throw DomainException::of(ErrorCode::ValidationFailed, [
                'order' => [__('Part of this order was already made good on a reported problem. Settle the rest on that report, not with a full refund.')],
                'given_back_minor' => $already,
                'currency' => $currency,
            ]);
        }

        $payment = $this->payments->refundForSupport($model, (int) $request->user()->id, trim($validated['reason']));

        $this->audit->record('order.support_refund_requested', $model, $request->user(), trim($validated['reason']), null, [
            'payment_id' => $payment->public_id,
            'amount_minor' => (int) $payment->getAttribute('amount_centimes'),
            'currency' => (string) $payment->getAttribute('currency'),
            'chat_id' => $validated['chat_id'] ?? null,
        ]);

        return ApiResponse::data([
            'payment_id' => $payment->public_id,
            'amount_minor' => (int) $payment->getAttribute('amount_centimes'),
            'currency' => (string) $payment->getAttribute('currency'),
            'status' => 'refund_requested',
        ], status: 201);
    }
}
