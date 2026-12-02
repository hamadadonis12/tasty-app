<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Payments;

use App\Application\Payments\PaymentService;
use App\Domain\Shared\ErrorCode;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Where a payment provider reports the outcome.
 *
 * Unauthenticated by session - the provider has none - and authenticated by
 * the signature on the body instead. An unsigned, mis-signed or stale
 * callback is refused with 401 and changes nothing. The raw body is what is
 * verified, never a re-encoded copy, because re-encoding changes the bytes.
 */
final class PaymentWebhookController extends Controller
{
    public function __invoke(Request $request, string $provider, PaymentService $payments): JsonResponse
    {
        $headers = array_map(fn (array $values): string => (string) ($values[0] ?? ''), $request->headers->all());

        $payment = $payments->applyCallback($provider, $request->getContent(), $headers);

        if ($payment === null) {
            return ApiResponse::error(ErrorCode::Unauthenticated);
        }

        return ApiResponse::data(['received' => true, 'status' => $payment->status->value]);
    }
}
