<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Audit\AuditLogger;
use App\Application\Menus\AvailabilityService;
use App\Application\Menus\BranchMenus;
use App\Application\Menus\MenuImages;
use App\Application\Menus\MenuSchedule;
use App\Domain\Accounts\Permission;
use App\Domain\Menus\Allergen;
use App\Domain\Menus\Availability;
use App\Domain\Menus\DietaryMark;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Resources\CataloguePresenter;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BranchMenuItem;
use App\Models\Menu;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemModifier;
use App\Models\MenuItemModifierGroup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class MenuController extends Controller
{
    use ResolvesOwnerBranch;

    public function __construct(
        private readonly AvailabilityService $availability,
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
        $request->validate(['menu' => ['nullable', 'uuid']]);
        $model = $this->authorizedBranchFor($request, $branch, 'view');

        // One menu at a time (restaurant ops, item 4): the one asked for,
        // else the first this branch sells, else the restaurant's first.
        $menu = $this->menuFor($model, $request->query('menu'));

        $categories = MenuCategory::where('restaurant_id', $model->restaurant_id)
            ->where('menu_id', $menu->id)
            ->with(['windows', 'items.windows', 'items.photos', 'items.modifierGroups.modifiers', 'items.branchSettings' => fn ($q) => $q->where('branch_id', $model->id)])
            ->orderBy('position')
            ->get();

        return ApiResponse::data([
            // Prices on this menu are in this currency (audit G-40).
            'branch' => ['id' => $model->public_id, 'name' => $model->name, 'currency' => (string) ($model->getAttribute('currency') ?? 'CDF')],
            'menu' => [
                'id' => (string) $menu->public_id,
                'name' => (string) $menu->name,
                // Whether this branch sells it; sections and dishes are
                // shared by every branch listed.
                'sold_here' => in_array((int) $menu->id, app(BranchMenus::class)->menuIds($model), true),
                'branch_ids' => $menu->branches()->pluck('branches.public_id')->values()->all(),
            ],
            'categories' => $categories->map(fn (MenuCategory $c): array => [
                'id' => $c->public_id,
                'name' => $c->name,
                'position' => $c->position,
                'serving_times' => MenuSchedule::present($c->getRelationValue('windows')),
                'items' => $c->items->map(fn (MenuItem $i): array => $this->item($i->setRelation('category', $c), $model))->values()->all(),
            ])->values()->all(),
        ]);
    }

    public function storeCategory(Request $request, string $branch): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'position' => ['nullable', 'integer', 'min:0', 'max:999'],
            // Which menu (restaurant ops, item 4); left out, the branch's first.
            'menu_id' => ['nullable', 'uuid'],
        ]);

        $model = $this->writableBranchFor($request, $branch);
        $this->authorizeMenu($request, $model);
        $menu = $this->menuFor($model, $validated['menu_id'] ?? null);

        $category = MenuCategory::create([
            'restaurant_id' => $model->restaurant_id,
            'menu_id' => $menu->id,
            'name' => $validated['name'],
            'position' => $validated['position'] ?? 0,
        ]);

        $this->audited('menu.category_created', $category, null, ['name' => $category->name, 'position' => $category->position]);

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
        $before = $record->only(array_keys($validated));
        $record->forceFill($validated)->save();
        $this->audited('menu.category_updated', $record, $before, $record->only(array_keys($validated)));

        return ApiResponse::data([
            'id' => $record->public_id, 'name' => $record->name, 'position' => $record->position,
        ]);
    }

    /**
     * Remove a section that has no dishes left (staging report, item 17).
     *
     * A section with dishes is refused, with how many: removing it would take
     * the dishes with it, and that is a decision to make dish by dish. The
     * section is kept in the bin (soft-deleted) like a removed dish, so past
     * orders and the audit log still name it; its serving times go with it.
     */
    public function destroyCategory(Request $request, string $branch, string $category): JsonResponse
    {
        $model = $this->writableBranchFor($request, $branch);
        $this->authorizeMenu($request, $model);

        $record = MenuCategory::where('public_id', $category)
            ->where('restaurant_id', $model->restaurant_id)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $dishes = $record->items()->count();
        if ($dishes > 0) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'category' => [trans_choice('This category still has :count dish. Move or remove it first.|This category still has :count dishes. Move or remove them first.', $dishes, ['count' => $dishes])],
            ]);
        }

        DB::transaction(function () use ($record): void {
            $record->windows()->delete();
            $record->delete();
        });
        $this->audited('menu.category_deleted', $record, ['name' => $record->name], null);

        return ApiResponse::noContent();
    }

    public function storeItem(Request $request, string $branch): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:1000'],
            'price_centimes' => ['required', 'integer', 'min:0', 'max:100000000'],
            'position' => ['nullable', 'integer', 'min:0', 'max:999'],
            // Allergen and dietary codes (audit G-125): codes, never sentences.
            'allergens' => ['sometimes', 'array', 'max:14'],
            'allergens.*' => ['string', Rule::in(Allergen::codes())],
            'dietary' => ['sometimes', 'array', 'max:7'],
            'dietary.*' => ['string', Rule::in(DietaryMark::codes())],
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
            'allergens' => array_values(array_unique($validated['allergens'] ?? [])),
            'dietary' => array_values(array_unique($validated['dietary'] ?? [])),
        ]);

        $this->audited('menu.item_created', $item, null, $item->only(['name', 'price_centimes', 'menu_category_id']));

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
            // The price before a discount, shown crossed out; null removes it.
            'compare_at_centimes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:999'],
            // Allergen and dietary codes (audit G-125): codes, never sentences.
            'allergens' => ['sometimes', 'array', 'max:14'],
            'allergens.*' => ['string', Rule::in(Allergen::codes())],
            'dietary' => ['sometimes', 'array', 'max:7'],
            'dietary.*' => ['string', Rule::in(DietaryMark::codes())],
        ]);
        foreach (['allergens', 'dietary'] as $marks) {
            if (array_key_exists($marks, $validated)) {
                $validated[$marks] = array_values(array_unique($validated[$marks] ?? []));
            }
        }

        $model = $this->writableBranchFor($request, $branch);
        $this->authorizeMenu($request, $model);

        $record = $this->itemFor($model, $item);
        $before = $record->only(array_keys($validated));
        $record->forceFill($validated)->save();
        // Who repriced what, from what (audit NF-008).
        $this->audited('menu.item_updated', $record, $before, $record->only(array_keys($validated)));

        return ApiResponse::data($this->item($record->fresh(), $model));
    }

    /**
     * Take a dish off the menu for good (every branch).
     *
     * Kept in the database so past orders and receipts still name it; it is
     * gone from every menu, basket check and search.
     */
    public function destroyItem(Request $request, string $branch, string $item): JsonResponse
    {
        $model = $this->writableBranchFor($request, $branch);
        $this->authorizeMenu($request, $model);

        $record = $this->itemFor($model, $item);
        $this->audited('menu.item_deleted', $record, $record->only(['name', 'price_centimes']), null);
        $record->delete();

        return ApiResponse::noContent();
    }

    public function uploadImage(Request $request, string $branch, string $item): JsonResponse
    {
        $request->validate([
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $model = $this->writableBranchFor($request, $branch);
        $this->authorizeMenu($request, $model);

        $record = $this->itemFor($model, $item);

        $before = $record->image_path;
        $path = app(MenuImages::class)->replace($record, $request->file('image'));
        $this->audited('menu.item_photo_changed', $record, ['image_path' => $before], ['image_path' => $path]);

        return ApiResponse::data($this->item($record->fresh(), $model));
    }

    /** Take the dish's photo off (staging report, S15). */
    public function removeImage(Request $request, string $branch, string $item): JsonResponse
    {
        $model = $this->writableBranchFor($request, $branch);
        $this->authorizeMenu($request, $model);

        $record = $this->itemFor($model, $item);
        $before = app(MenuImages::class)->removeCover($record);
        if ($before !== null) {
            $this->audited('menu.item_photo_removed', $record, ['image_path' => $before], ['image_path' => null]);
        }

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

        $before = $record->branchSettings()->where('branch_id', $model->id)->value('availability');
        $setting = $this->availability->set($model, $record, Availability::from($validated['availability']));
        $this->audited('menu.item_availability_set', $record,
            ['branch' => $model->public_id, 'availability' => $before instanceof Availability ? $before->value : $before],
            ['branch' => $model->public_id, 'availability' => Availability::from($validated['availability'])->value]);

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

        $previous = $record->branchSettings()->where('branch_id', $model->id)->first(['stock_count', 'low_stock_threshold']);

        $this->availability->setStock(
            $model,
            $record,
            $validated['stock_count'],
            $validated['low_stock_threshold'] ?? null,
            isset($validated['expected_stock_count']) ? (int) $validated['expected_stock_count'] : null,
            $request->has('expected_stock_count'),
        );

        $this->audited('menu.item_stock_set', $record,
            ['branch' => $model->public_id, 'stock_count' => $previous?->getAttribute('stock_count'), 'low_stock_threshold' => $previous?->getAttribute('low_stock_threshold')],
            ['branch' => $model->public_id, 'stock_count' => $validated['stock_count'], 'low_stock_threshold' => $validated['low_stock_threshold'] ?? null]);

        return ApiResponse::data($this->item($record->fresh(), $model));
    }

    /*
     * Option groups and extras - sizes, sauces, add-ons (audit NF-027).
     *
     * Restaurants could not create or change them; every option went through
     * TastyLife staff. Past orders keep the name and price they were sold at,
     * so deleting an option never changes an old receipt.
     */

    public function storeOptionGroup(Request $request, string $branch, string $item): JsonResponse
    {
        $validated = $this->validateGroup($request, creating: true);

        $model = $this->writableBranchFor($request, $branch);
        $this->authorizeMenu($request, $model);
        $record = $this->itemFor($model, $item);

        $group = DB::transaction(function () use ($record, $validated): MenuItemModifierGroup {
            /** @var MenuItemModifierGroup $group */
            $group = $record->modifierGroups()->create([
                'name' => $validated['name'],
                'min_select' => $validated['min_select'] ?? 0,
                'max_select' => $validated['max_select'] ?? 1,
                'required' => $validated['required'] ?? false,
                'position' => (int) $record->modifierGroups()->max('position') + 1,
            ]);

            foreach (array_values($validated['options'] ?? []) as $i => $option) {
                $group->modifiers()->create([
                    'name' => $option['name'],
                    'price_delta_centimes' => $option['price_delta_centimes'] ?? 0,
                    'position' => $i,
                ]);
            }

            return $group;
        });

        $this->audited('menu.option_group_created', $group, null, $group->only(['name', 'min_select', 'max_select', 'required']));

        return ApiResponse::data($this->item($record->fresh(), $model), status: 201);
    }

    public function updateOptionGroup(Request $request, string $branch, string $group): JsonResponse
    {
        $validated = $this->validateGroup($request, creating: false);

        $model = $this->writableBranchFor($request, $branch);
        $this->authorizeMenu($request, $model);
        $record = $this->groupFor($model, $group);

        $merged = array_merge($record->only(['min_select', 'max_select', 'required']), $validated);
        $this->checkSelectionRule((int) $merged['min_select'], (int) $merged['max_select'], (bool) $merged['required'], (int) $record->modifiers()->count());

        $before = $record->only(array_keys($validated));
        $record->forceFill($validated)->save();
        $this->audited('menu.option_group_updated', $record, $before, $record->only(array_keys($validated)));

        return ApiResponse::data($this->item($this->itemOf($record), $model));
    }

    public function destroyOptionGroup(Request $request, string $branch, string $group): JsonResponse
    {
        $model = $this->writableBranchFor($request, $branch);
        $this->authorizeMenu($request, $model);
        $record = $this->groupFor($model, $group);
        $item = $this->itemOf($record);

        $this->audited('menu.option_group_deleted', $record, $record->only(['name']), null);
        $record->delete();

        return ApiResponse::data($this->item($item->fresh(), $model));
    }

    public function storeOption(Request $request, string $branch, string $group): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'price_delta_centimes' => ['nullable', 'integer', 'min:0', 'max:100000000'],
        ]);

        $model = $this->writableBranchFor($request, $branch);
        $this->authorizeMenu($request, $model);
        $record = $this->groupFor($model, $group);

        $option = $record->modifiers()->create([
            'name' => $validated['name'],
            'price_delta_centimes' => $validated['price_delta_centimes'] ?? 0,
            'position' => (int) $record->modifiers()->max('position') + 1,
        ]);

        $this->audited('menu.option_created', $option, null, $option->only(['name', 'price_delta_centimes']));

        return ApiResponse::data($this->item($this->itemOf($record), $model), status: 201);
    }

    public function updateOption(Request $request, string $branch, string $option): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'price_delta_centimes' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
        ]);

        $model = $this->writableBranchFor($request, $branch);
        $this->authorizeMenu($request, $model);
        $record = $this->optionFor($model, $option);

        $before = $record->only(array_keys($validated));
        $record->forceFill($validated)->save();
        // A price change on an extra is a price change (audit NF-008).
        $this->audited('menu.option_updated', $record, $before, $record->only(array_keys($validated)));

        return ApiResponse::data($this->item($this->itemOf($this->groupOf($record)), $model));
    }

    public function destroyOption(Request $request, string $branch, string $option): JsonResponse
    {
        $model = $this->writableBranchFor($request, $branch);
        $this->authorizeMenu($request, $model);
        $record = $this->optionFor($model, $option);
        $group = $this->groupOf($record);

        // The group's rule must still be possible without this option.
        $remaining = (int) $group->modifiers()->count() - 1;
        if ((int) $group->getAttribute('min_select') > $remaining) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'option' => [__('This group needs at least :count options. Lower its minimum first.', ['count' => (int) $group->getAttribute('min_select')])],
            ]);
        }

        $this->audited('menu.option_deleted', $record, $record->only(['name', 'price_delta_centimes']), null);
        $record->delete();

        return ApiResponse::data($this->item($this->itemOf($group), $model));
    }

    /** @return array<string, mixed> */
    private function validateGroup(Request $request, bool $creating): array
    {
        $validated = $request->validate([
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:120'],
            'min_select' => ['sometimes', 'integer', 'min:0', 'max:20'],
            // 0 means no ceiling.
            'max_select' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'required' => ['sometimes', 'boolean'],
            'options' => [$creating ? 'sometimes' : 'prohibited', 'array', 'max:30'],
            'options.*.name' => ['required', 'string', 'max:120'],
            'options.*.price_delta_centimes' => ['nullable', 'integer', 'min:0', 'max:100000000'],
        ]);

        if ($creating) {
            $this->checkSelectionRule(
                (int) ($validated['min_select'] ?? 0),
                (int) ($validated['max_select'] ?? 1),
                (bool) ($validated['required'] ?? false),
                count($validated['options'] ?? []),
            );
        }

        return $validated;
    }

    /** A rule a customer can actually satisfy. */
    private function checkSelectionRule(int $min, int $max, bool $required, int $options): void
    {
        $problem = match (true) {
            $max > 0 && $min > $max => __('The minimum cannot be more than the maximum.'),
            $required && $min < 1 => __('A required group needs a minimum of at least 1.'),
            $min > $options && $options > 0 => __('The minimum is more than the number of options.'),
            default => null,
        };

        if ($problem !== null) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['min_select' => [$problem]]);
        }
    }

    private function groupFor(Branch $branch, string $publicId): MenuItemModifierGroup
    {
        return MenuItemModifierGroup::where('public_id', $publicId)
            ->whereHas('item.category', fn ($q) => $q->where('restaurant_id', $branch->restaurant_id))
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    private function optionFor(Branch $branch, string $publicId): MenuItemModifier
    {
        return MenuItemModifier::where('public_id', $publicId)
            ->whereHas('group.item.category', fn ($q) => $q->where('restaurant_id', $branch->restaurant_id))
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    private function itemOf(MenuItemModifierGroup $group): MenuItem
    {
        return MenuItem::whereKey($group->getAttribute('menu_item_id'))->firstOrFail();
    }

    private function groupOf(MenuItemModifier $option): MenuItemModifierGroup
    {
        return MenuItemModifierGroup::whereKey($option->getAttribute('menu_item_modifier_group_id'))->firstOrFail();
    }

    /**
     * Every menu write leaves a record with the values before and after
     * (audit NF-008): nobody could tell who repriced an item or set it to zero.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function audited(string $action, Model $subject, ?array $before, ?array $after): void
    {
        app(AuditLogger::class)->record(action: $action, subject: $subject, before: $before, after: $after);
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

    /** A menu of the branch's restaurant: the one named, or the branch's first. */
    private function menuFor(Branch $branch, mixed $publicId): Menu
    {
        if (is_string($publicId) && $publicId !== '') {
            return Menu::where('public_id', $publicId)->where('restaurant_id', $branch->restaurant_id)
                ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        }

        $ids = app(BranchMenus::class)->menuIds($branch);

        return ($ids === [] ? null : Menu::find($ids[0])) ?? app(BranchMenus::class)->defaultMenu((int) $branch->restaurant_id);
    }

    private function item(MenuItem $item, Branch $branch): array
    {
        $setting = $item->branchSettings->firstWhere('branch_id', $branch->id)
            ?? BranchMenuItem::where('branch_id', $branch->id)->where('menu_item_id', $item->id)->first();

        $details = CataloguePresenter::itemDetails($item, $branch);

        return [
            'id' => $item->public_id,
            'name' => $item->name,
            'description' => $item->description,
            'price_centimes' => $item->price_centimes,
            'compare_at_centimes' => $item->getAttribute('compare_at_centimes') === null ? null : (int) $item->getAttribute('compare_at_centimes'),
            // This branch's own price, null when it sells at the menu price,
            // and what customers here pay (restaurant ops, item 4).
            'branch_price_centimes' => $setting?->getAttribute('price_centimes'),
            'effective_price_centimes' => BranchMenus::price($item, $setting),
            'image_url' => MenuImages::url($item->image_path),
            // Smaller copies of the cover: a square for lists, a medium one for the dish page.
            'image_variants' => MenuImages::variantUrls($item),
            'category_id' => $item->category?->public_id,
            'position' => $item->position,

            // As customers get it now (staging report, S5): a "sold out until
            // next opening" whose opening has come is available again, so
            // the portal no longer shows sold out while the app sells it.
            'availability' => ($setting?->effectiveAvailability() ?? Availability::Available)->value,
            'availability_label' => ($setting?->effectiveAvailability() ?? Availability::Available)->label(),
            'out_of_stock_until' => $setting?->effectiveAvailability() === Availability::OutOfStockUntilOpen
                ? $setting->out_of_stock_until?->toIso8601String()
                : null,
            'is_orderable' => $setting === null ? true : $setting->isOrderable(),
            'stock_count' => $setting?->stock_count,
            'low_stock_threshold' => $setting?->low_stock_threshold,
            'is_low_stock' => (bool) $setting?->isLowOnStock(),

            // Allergens, dietary marks, gallery and serving times (audit G-125).
            'allergens' => $details['allergens'],
            'dietary' => $details['dietary'],
            'photos' => $details['photos'],
            'serving_times' => $details['serving_times'],
            'served_now' => $details['served_now'],
            'own_serving_times' => MenuSchedule::present($item->windows),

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
