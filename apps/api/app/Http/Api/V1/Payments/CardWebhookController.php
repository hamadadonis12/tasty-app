<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Payments;

use App\Application\Wallet\WalletCards;
use App\Domain\Shared\ErrorCode;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Where the card provider says a card was saved on its page
 * (docs/ops/wallet.md). Authenticated by the signature on the raw body, like
 * the payment webhook; anything else is refused with 401.
 */
final class CardWebhookController extends Controller
{
    public function __invoke(Request $request, string $provider, WalletCards $cards): JsonResponse
    {
        $headers = array_map(fn (array $values): string => (string) ($values[0] ?? ''), $request->headers->all());

        if (! $cards->saveFromProvider($provider, $request->getContent(), $headers)) {
            return ApiResponse::error(ErrorCode::Unauthenticated);
        }

        return ApiResponse::data(['received' => true]);
    }
}
