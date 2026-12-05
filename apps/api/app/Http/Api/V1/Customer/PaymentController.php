<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Payments\PaymentOptions;
use App\Application\Payments\PaymentService;
use App\Domain\Payments\PaymentGateway;
use App\Domain\Payments\PaymentMethod;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Paying for one's own order by mobile money.
 *
 * Starting a payment prompts the customer's phone; the app then watches the
 * payment (or the realtime feed) until the provider's answer arrives. The
 * customer can never mark a payment paid - only a signed provider callback
 * can.
 */
final class PaymentController extends Controller
{
    use ResolvesCustomer;

    /**
     * The ways to pay at checkout, and whether payments are simulated
     * (tracker CA-14). Open to guests, like cart pricing: the checkout
     * screen is shown before anyone signs in.
     */
    public function options(Request $request, PaymentOptions $options): JsonResponse
    {
        return ApiResponse::data($options->forCustomer($request->user()));
    }

    public function store(Request $request, string $order, PaymentService $payments): JsonResponse
    {
        $validated = $request->validate([
            // Optional for an order paid by mobile money: the network chosen
            // at checkout is used (tracker CA-14).
            'method' => ['nullable', Rule::enum(PaymentMethod::class)],
            'phone' => ['required', 'string', 'max:24'],
        ]);

        $customer = $this->customer($request);
        $model = Order::where('public_id', $order)->where('customer_id', $customer->id)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $payment = $payments->start(
            $model,
            $customer,
            isset($validated['method']) ? PaymentMethod::from($validated['method']) : null,
            $validated['phone'],
        );

        return ApiResponse::data(self::present($payment), status: 201);
    }

    public function show(Request $request, string $payment): JsonResponse
    {
        $model = Payment::where('public_id', $payment)
            ->where('customer_id', $this->customer($request)->id)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        return ApiResponse::data(self::present($model));
    }

    /** @return array<string, mixed> */
    public static function present(Payment $payment): array
    {
        return [
            'id' => $payment->public_id,
            'order_id' => $payment->order->public_id,
            'status' => $payment->status->value,
            'method' => $payment->method->value,
            'payer' => '••••'.$payment->payer_last4,
            'amount_centimes' => $payment->amount_centimes,
            'currency' => $payment->currency,
            'failure_reason' => $payment->failure_reason,
            'succeeded_at' => $payment->succeeded_at?->toIso8601String(),
            // Given back after the order was cancelled (tracker RM-21).
            'refunded_at' => $payment->refunded_at?->toIso8601String(),
            // Said plainly, so no screen can show a simulated payment as a
            // real charge.
            'simulated' => app(PaymentGateway::class)->isSimulated() && $payment->provider === 'simulated',
        ];
    }
}
