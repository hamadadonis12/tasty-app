<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Customers\CatalogueCache;
use App\Application\Customers\ServiceabilityService;
use App\Domain\Menus\Availability;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\MenuCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Browsing, for guests and signed-in customers alike.
 *
 * Deliberately open: a guest must be able to reach Home, pick a temporary
 * location and see what can reach them without an account. Nothing here
 * returns anything private, and coverage is still decided server-side.
 */
final class DiscoveryController extends Controller
{
    public function __construct(
        private readonly ServiceabilityService $serviceability,
        private readonly CatalogueCache $cache,
    ) {}

    /**
     * Can we deliver here at all?
     */
    public function check(Request $request): JsonResponse
    {
        $validated = $this->coordinates($request);

        return ApiResponse::data(
            $this->serviceability->check($validated['lat'], $validated['lng'])
        );
    }

    /**
     * Restaurants that can reach this point.
     */
    public function restaurants(Request $request): JsonResponse
    {
        $validated = $this->coordinates($request);
        $cell = $this->serviceability->cellFor($validated['lat'], $validated['lng']);

        // Keyed on the cell, not the point: everything in this answer -
        // coverage, ranking, the grid ETA - is decided per cell, so every
        // customer in the same hexagon gets the same list.
        return ApiResponse::data($this->cache->remember(
            "restaurants:{$cell}",
            CatalogueCache::LISTING_SECONDS,
            fn (): array => $this->restaurantsPayload($validated['lat'], $validated['lng'], $cell),
        ));
    }

    private function restaurantsPayload(float $lat, float $lng, string $cell): array
    {
        $results = $this->serviceability->serviceableBranches($lat, $lng);

        return [
            'h3_cell' => $cell,
            'restaurants' => $results->map(fn (array $row): array => [
                'id' => $row['branch']->restaurant->public_id,
                'branch_id' => $row['branch']->public_id,
                'name' => $row['branch']->restaurant->name,
                'branch' => $row['branch']->name,
                'slug' => $row['branch']->restaurant->slug,
                'description' => $row['branch']->restaurant->description,
                'address' => $row['branch']->address,
                'is_open' => $row['is_open'],
                'next_opening_at' => $row['next_opening_at'],
                // Coverage, opening hours and restaurant status, already
                // combined - the app renders this rather than deciding it.
                'orderable' => $row['orderable'],
                'promoted' => $row['promoted'],
                'eta' => $row['eta'],
            ])->values()->all(),
        ];
    }

    /**
     * The menu for one branch, as it stands for this customer's location.
     */
    public function menu(Request $request, string $branch): JsonResponse
    {
        $validated = $this->coordinates($request);

        $model = Branch::where('public_id', $branch)
            ->with(['restaurant', 'deliveryZone'])
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        /*
         * Coverage is re-checked here, not assumed from the listing.
         *
         * A customer can hold a link, change location, and come back - and the
         * menu must not quietly become orderable from an address the branch
         * cannot reach.
         */
        if (! $this->serviceability->branchCovers($model, $validated['lat'], $validated['lng'])) {
            throw DomainException::of(ErrorCode::BranchNotAccessible, [
                'hint' => 'out_of_coverage',
            ], 'This restaurant does not deliver to the selected address.');
        }

        // Coverage above is per customer and never cached; the menu below is
        // per branch and is.
        return ApiResponse::data($this->cache->remember(
            "menu:{$model->id}",
            CatalogueCache::MENU_SECONDS,
            fn (): array => $this->menuPayload($model),
        ));
    }

    private function menuPayload(Branch $model): array
    {
        $categories = MenuCategory::where('restaurant_id', $model->restaurant_id)
            ->with([
                'items.modifierGroups.modifiers',
                'items.branchSettings' => fn ($q) => $q->where('branch_id', $model->id),
            ])
            ->orderBy('position')
            ->get();

        return [
            'restaurant' => [
                'id' => $model->restaurant->public_id,
                'name' => $model->restaurant->name,
                'description' => $model->restaurant->description,
            ],
            'branch' => [
                'id' => $model->public_id,
                'name' => $model->name,
                'address' => $model->address,
                'preparation_minutes' => $model->preparation_minutes,
            ],
            'categories' => $categories->map(fn (MenuCategory $c): array => [
                'id' => $c->public_id,
                'name' => $c->name,
                'items' => $c->items
                    // Hidden items are absent entirely; an out-of-stock item is
                    // shown and marked, because a regular who came for it
                    // should learn it is sold out rather than that it never
                    // existed.
                    ->filter(function ($item) use ($model): bool {
                        $setting = $item->branchSettings->firstWhere('branch_id', $model->id);

                        return $setting === null
                            || $setting->availability->isVisibleToCustomers();
                    })
                    ->map(function ($item) use ($model): array {
                        $setting = $item->branchSettings->firstWhere('branch_id', $model->id);

                        return [
                            'id' => $item->public_id,
                            'name' => $item->name,
                            // The handle the app hangs bundled artwork on. A
                            // stable identifier, because a display name gets
                            // edited and translated and the picture would
                            // silently disappear with it.
                            'asset_key' => $item->asset_key,
                            'description' => $item->description,
                            'price_centimes' => $item->price_centimes,
                            'image_url' => $item->image_path === null
                                ? null : asset('storage/'.$item->image_path),
                            'available' => $setting === null ? true : $setting->isOrderable(),
                            'availability' => ($setting?->availability ?? Availability::Available)->value,
                            'out_of_stock_until' => $setting?->out_of_stock_until?->toIso8601String(),
                            'modifier_groups' => $item->modifierGroups->map(fn ($g): array => [
                                'id' => $g->public_id,
                                'name' => $g->name,
                                'required' => $g->required,
                                'min_select' => $g->min_select,
                                'max_select' => $g->max_select,
                                'modifiers' => $g->modifiers->map(fn ($m): array => [
                                    'id' => $m->public_id,
                                    'name' => $m->name,
                                    'price_delta_centimes' => $m->price_delta_centimes,
                                ])->values()->all(),
                            ])->values()->all(),
                        ];
                    })->values()->all(),
            ])->values()->all(),
        ];
    }

    /**
     * @return array{lat: float, lng: float}
     *
     * Cast at the boundary. Query-string values arrive as strings, and under
     * strict_types every service below would reject them - as a 500 rather
     * than as the validation error it looks like.
     */
    private function coordinates(Request $request): array
    {
        $validated = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
        ]);

        return ['lat' => (float) $validated['lat'], 'lng' => (float) $validated['lng']];
    }
}
