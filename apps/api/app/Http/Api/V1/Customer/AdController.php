<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Promotions\AdBanners;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Promoted banners for the customer app's Home (owner request, like
 * HungerStation): the top carousel and the "Picked for you" row.
 *
 * Open to guests, like the rest of browsing. Seen and tapped are sent back
 * in batches and only counted (AdBanners::record).
 */
final class AdController extends Controller
{
    public function __construct(private readonly AdBanners $banners) {}

    /**
     * The banners that apply where the customer is, in display order.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
        ]);

        return ApiResponse::data($this->banners->forPoint((float) $validated['lat'], (float) $validated['lng']));
    }

    /**
     * Banners seen and tapped since the last batch.
     */
    public function events(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'events' => ['required', 'array', 'min:1', 'max:'.AdBanners::MAX_EVENTS],
            'events.*.banner_id' => ['required', 'uuid'],
            'events.*.kind' => ['required', Rule::in(['impression', 'tap'])],
        ]);

        // The account when signed in, the address otherwise; used only to
        // count a viewer once a day, never stored.
        $viewer = $request->user() !== null ? 'user:'.$request->user()->getKey() : 'ip:'.$request->ip();

        $counted = $this->banners->record(array_map(
            fn (array $e): array => ['banner_id' => (string) $e['banner_id'], 'kind' => (string) $e['kind']],
            array_values($validated['events']),
        ), $viewer);

        return ApiResponse::data(['counted' => $counted], status: 202);
    }
}
