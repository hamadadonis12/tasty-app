<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Customers\ServiceabilityService;
use App\Application\Menus\BranchMenus;
use App\Http\Api\V1\Resources\CataloguePresenter;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\MenuCombo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Meal deals near the customer, for the app's Offer zone (TastyLife Plus
 * package, "Meal deals" filter): the combos of branches that deliver to the
 * point, that save something against buying the dishes one by one, biggest
 * saving first. Each names its branch, so the card opens that restaurant.
 *
 * The same combos and savings as the menu shows (CataloguePresenter::combo,
 * staging report S4), and only combos whose every dish is on the branch's
 * menus. Advisory like the rest of browsing: checkout prices the bag again.
 */
final class MealDealsController extends Controller
{
    /** At most this many deals in one answer. */
    private const LIMIT = 40;

    public function __construct(
        private readonly ServiceabilityService $serviceability,
        private readonly BranchMenus $menus,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
        ]);

        $deals = [];
        foreach ($this->serviceability->serviceableBranches((float) $validated['lat'], (float) $validated['lng']) as $row) {
            /** @var Branch $branch */
            $branch = $row['branch'];
            $branch->loadMissing('restaurant');
            $menuIds = $this->menus->menuIds($branch);

            $combos = MenuCombo::query()
                ->where('restaurant_id', $branch->getAttribute('restaurant_id'))
                ->where('active', true)
                ->with('components.item.category')
                ->orderBy('position')
                ->get()
                ->filter(fn (MenuCombo $c): bool => $c->components->isNotEmpty() && $c->components->every(
                    fn ($component): bool => in_array((int) $component->item?->category?->getAttribute('menu_id'), $menuIds, true),
                ));

            foreach ($combos as $combo) {
                $presented = CataloguePresenter::combo($combo, $branch);
                if ($presented['saving_centimes'] <= 0) {
                    continue;
                }

                $deals[] = $presented + [
                    'currency' => (string) ($branch->getAttribute('currency') ?? 'CDF'),
                    'restaurant' => ['id' => $branch->restaurant->public_id, 'name' => $branch->restaurant->name],
                    'branch' => ['id' => $branch->public_id, 'name' => $branch->name],
                ];
            }
        }

        usort($deals, fn (array $a, array $b): int => $b['saving_centimes'] <=> $a['saving_centimes']);

        return ApiResponse::data(array_slice($deals, 0, self::LIMIT));
    }
}
