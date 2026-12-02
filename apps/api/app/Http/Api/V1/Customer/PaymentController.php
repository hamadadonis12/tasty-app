<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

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

    public function store(Request $request, string $order, PaymentService $payments): JsonResponse
    {
        $validated = $request->validate([
            'method' => ['required', Rule::enum(PaymentMethod::class)],
            'phone' => ['required', 'string', 'max:24'],
        ]);

        $customer = $this->customer($request);
        $model = Order::where('public_id', $order)->where('customer_id', $customer->id)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $payment = $payments->start($model, $customer, PaymentMethod::from($validated['method']), $validated['phone']);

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
            // Said plainly, so no screen can show a simulated payment as a
            // real charge.
            'simulated' => app(PaymentGateway::class)->isSimulated() && $payment->provider === 'simulated',
        ];
    }
}
