<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Partner;

use App\Application\Partners\PartnerReads;
use App\Domain\Orders\OrderStatus;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\PartnerApp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Partner API: orders of the partner's restaurants (tracker G-126,
 * docs/api/partner.md). Read-only; needs the `orders:read` scope.
 */
final class PartnerOrderController extends Controller
{
    public function __construct(private readonly PartnerReads $reads) {}

    /**
     * Orders, most recently changed first, a page at a time.
     *
     * Pass `next_cursor` from one answer as `cursor` to get the next page.
     * `updated_since` (ISO 8601) returns only orders changed since then, for
     * a partner catching up after a webhook gap.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'restaurant_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(array_map(fn (OrderStatus $s): string => $s->value, OrderStatus::cases()))],
            'updated_since' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'cursor' => ['nullable', 'string', 'max:500'],
        ]);

        $page = $this->reads->orders($this->app($request), $validated);

        return ApiResponse::data(
            array_map(fn ($order): array => PartnerReads::presentOrder($order), $page->items()),
            meta: [
                'per_page' => $page->perPage(),
                'next_cursor' => $page->nextCursor()?->encode(),
            ],
        );
    }

    public function show(Request $request, string $order): JsonResponse
    {
        return ApiResponse::data(PartnerReads::presentOrder($this->reads->order($this->app($request), $order)));
    }

    private function app(Request $request): PartnerApp
    {
        return $request->attributes->get('partner_app');
    }
}
