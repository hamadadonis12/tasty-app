<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Partner;

use App\Application\Partners\PartnerReads;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\PartnerApp;
use App\Models\Restaurant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Partner API: the partner's restaurants and their menus (tracker G-126,
 * docs/api/partner.md). Read-only; needs the `menu:read` scope.
 */
final class PartnerMenuController extends Controller
{
    public function __construct(private readonly PartnerReads $reads) {}

    /** The restaurants this key may read. */
    public function restaurants(Request $request): JsonResponse
    {
        return ApiResponse::data($this->reads->restaurants($this->app($request))->orderBy('name')->get()
            ->map(fn (Restaurant $r): array => [
                'id' => (string) $r->getAttribute('public_id'),
                'name' => (string) $r->getAttribute('name'),
                'currency' => (string) ($r->getAttribute('currency') ?? 'CDF'),
            ])->values()->all());
    }

    /** One restaurant's menu, with each item's availability per branch. */
    public function menu(Request $request, string $restaurant): JsonResponse
    {
        return ApiResponse::data($this->reads->menu($this->reads->restaurant($this->app($request), $restaurant)));
    }

    private function app(Request $request): PartnerApp
    {
        return $request->attributes->get('partner_app');
    }
}
