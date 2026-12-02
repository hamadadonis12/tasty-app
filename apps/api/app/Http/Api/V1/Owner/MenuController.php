<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Menus\AvailabilityService;
use App\Application\Menus\MenuImages;
use App\Application\Restaurants\BranchSchedule;
use App\Domain\Accounts\Permission;
use App\Domain\Menus\Availability;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BranchMenuItem;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class MenuController extends Controller
{
    use ResolvesOwnerBranch;

    public function __construct(
        private readonly AvailabilityService $availability,
        private readonly BranchSchedule $schedule,
    ) {}

    /**
     * The menu as it stands at one branch.
     *
     * Item text and price are restaurant-wide; availability and stock are
     * per branch. Both are returned together because that is the only view an
     * owner ever wants - "what can this kitchen sell right now".
     */
    public function index(Request $request, string $branch): JsonResponse
    {
        $model = $this->authorizedBranchFor($request, $branch, 'view');

        $categories = MenuCategory::where('restaurant_id', $model->restaurant_id)
            ->with(['items.modifierGroups.modifiers', 'items.branchSettings' => fn ($q) => $q->where('branch_id', $model->id)])
            ->orderBy('position')
            ->get();

        return ApiResponse::data([
            'branch' => ['id' => $model->public_id, 'name' => $model->name],
            'categories' => $categories->map(fn (MenuCategory $c): array => [
                'id' => $c->public_id,
                'name' => $c->name,
                'position' => $c->position,
                'items' => $c->items->map(fn (MenuItem $i): array => $this->item($i, $model))->values()->all(),
            ])->values()->all(),
        ]);
    }

    public function storeCategory(Request $request, string $branch): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'position' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $model = $this->writableBranchFor($request, $branch);
        $this->authorizeMenu($request, $model);

        $category = MenuCategory::create([
            'restaurant_id' => $model->restaurant_id,
            'name' => $validated['name'],
            'position' => $validated['position'] ?? 0,
        ]);

        return ApiResponse::data([
            'id' => $category->public_id, 'name' => $category->name, 'position' => $category->position,
        ], status: 201);
    }

    public function updateCategory(Request $request, string $branch, string $category): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:999'],
        ]);

        $model = $this->writableBranchFor($request, $branch);
        $this->authorizeMenu($request, $model);

        $record = MenuCategory::where('public_id', $category)
            ->where('restaurant_id', $model->restaurant_id)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        // Only the two fields above. restaurant_id is not assignable, so a
        // category cannot be moved into somebody else's restaurant.
        $record->forceFill($validated)->save();

        return ApiResponse::data([
            'id' => $record->public_id, 'name' => $record->name, 'position' => $record->position,
        ]);
    }

    public function storeItem(Request $request, string $branch): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:1000'],
            'price_centimes' => ['required', 'integer', 'min:0', 'max:100000000'],
            'position' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $model = $this->writableBranchFor($request, $branch);
        $this->authorizeMenu($request, $model);

        $category = MenuCategory::where('public_id', $validated['category_id'])
            ->where('restaurant_id', $model->restaurant_id)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $item = MenuItem::create([
            'menu_category_id' => $category->id,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'price_centimes' => $validated['price_centimes'],
            'position' => $validated['position'] ?? 0,
        ]);

        return ApiResponse::data($this->item($item->fresh(), $model), status: 201);
    }

    /**
     * Name, description and price - the staged edits.
     *
     * Kept separate from availability because the risk differs. These change
     * what a customer is charged and are held until Save; availability is a
     * mid-service decision that saves immediately.
     */
    public function updateItem(Request $request, string $branch, string $item): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:160'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'price_centimes' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:999'],
        ]);

        $model = $this->writableBranchFor($request, $branch);
        $this->authorizeMenu($request, $model);

        $record = $this->itemFor($model, $item);
        $record->forceFill($validated)->save();

        return ApiResponse::data($this->item($record->fresh(), $model));
    }

    public function uploadImage(Request $request, string $branch, string $item): JsonResponse
    {
        $request->validate([
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $model = $this->writableBranchFor($request, $branch);
        $this->authorizeMenu($request, $model);

        $record = $this->itemFor($model, $item);

        app(MenuImages::class)->replace($record, $request->file('image'));

        return ApiResponse::data($this->item($record->fresh(), $model));
    }

    /**
     * Availability, saved immediately.
     */
    public function setAvailability(Request $request, string $branch, string $item): JsonResponse
    {
        $validated = $request->validate([
            'availability' => ['required', Rule::in(array_map(fn ($a) => $a->value, Availability::cases()))],
        ]);

        $model = $this->writableBranchFor($request, $branch);

        if (! $this->user($request)->hasPermissionTo(Permission::OwnerInventoryManage->value)) {
            throw DomainException::of(ErrorCode::Forbidden);
        }

        $record = $this->itemFor($model, $item);

        $setting = $this->availability->set($model, $record, Availability::from($validated['availability']));

        return ApiResponse::data($this->item($record->fresh(), $model) + [
            // Reversible, which is what makes an immediate save safe to offer
            // Undo on - the portal uses this rather than assuming.
            'reversible' => $setting->availability->isReversible(),
        ]);
    }

    public function setInventory(Request $request, string $branch, string $item): JsonResponse
    {
        $validated = $request->validate([
            'stock_count' => ['present', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'low_stock_threshold' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            // The count the owner was looking at; when sent, the save is
            // refused if sales changed it meanwhile (audit G-172).
            'expected_stock_count' => ['nullable', 'integer', 'min:0'],
        ]);

        $model = $this->writableBranchFor($request, $branch);

        if (! $this->user($request)->hasPermissionTo(Permission::OwnerInventoryManage->value)) {
            throw DomainException::of(ErrorCode::Forbidden);
        }

        $record = $this->itemFor($model, $item);

        $this->availability->setStock(
            $model,
            $record,
            $validated['stock_count'],
            $validated['low_stock_threshold'] ?? null,
            isset($validated['expected_stock_count']) ? (int) $validated['expected_stock_count'] : null,
            $request->has('expected_stock_count'),
        );

        return ApiResponse::data($this->item($record->fresh(), $model));
    }

    private function itemFor(Branch $branch, string $publicId): MenuItem
    {
        $item = MenuItem::where('public_id', $publicId)
            ->whereHas('category', fn ($q) => $q->where('restaurant_id', $branch->restaurant_id))
            ->first();

        if ($item === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return $item;
    }

    private function authorizeMenu(Request $request, Branch $branch): void
    {
        // Staff run the kitchen and may mark things out of stock; changing a
        // price is an owner's decision.
        if (! $this->user($request)->hasPermissionTo(Permission::OwnerMenuManage->value)) {
            throw DomainException::of(ErrorCode::Forbidden);
        }
    }

    private function item(MenuItem $item, Branch $branch): array
    {
        $setting = $item->branchSettings->firstWhere('branch_id', $branch->id)
            ?? BranchMenuItem::where('branch_id', $branch->id)->where('menu_item_id', $item->id)->first();

        return [
            'id' => $item->public_id,
            'name' => $item->name,
            'description' => $item->description,
            'price_centimes' => $item->price_centimes,
            'image_url' => MenuImages::url($item->image_path),
            'position' => $item->position,

            'availability' => $setting?->availability->value ?? Availability::Available->value,
            'availability_label' => ($setting?->availability ?? Availability::Available)->label(),
            'out_of_stock_until' => $setting?->out_of_stock_until?->toIso8601String(),
            'is_orderable' => $setting === null ? true : $setting->isOrderable(),
            'stock_count' => $setting?->stock_count,
            'low_stock_threshold' => $setting?->low_stock_threshold,
            'is_low_stock' => (bool) $setting?->isLowOnStock(),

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
    }
}
