<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Audit\AuditLogger;
use App\Application\Customers\CatalogueCache;
use App\Application\Menus\BranchMenus;
use App\Application\Menus\MenuSchedule;
use App\Application\Restaurants\RestaurantAccess;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BranchMenuItem;
use App\Models\Menu;
use App\Models\MenuAvailabilityWindow;
use App\Models\MenuItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A restaurant's menus, and which branch sells which (restaurant ops,
 * item 4; docs/product/restaurant-ops-research.md).
 *
 * A menu given to several branches is shared: its sections and dishes are
 * edited once for all of them (through MenuController, as before). To give
 * one branch its own version, copy the menu for that branch. A branch's own
 * price for a dish is set here too; its availability stays on
 * MenuController.
 *
 * Changing menus is an owner's decision (the menu permission). Every write
 * refuses the read-only "all branches" view.
 */
final class MenusController extends Controller
{
    use ResolvesOwnerBranch;

    public function __construct(
        private readonly BranchMenus $menus,
        private readonly AuditLogger $audit,
        private readonly CatalogueCache $cache,
    ) {}

    /** Every menu of the restaurant, with the branches that sell it. */
    public function index(Request $request, string $branch): JsonResponse
    {
        $model = $this->authorizedBranchFor($request, $branch, 'view');
        $this->menus->defaultMenu((int) $model->restaurant_id);
        $sold = $this->menus->menuIds($model);
        $branches = app(RestaurantAccess::class)->branchesFor($this->user($request))
            ->where('restaurant_id', $model->restaurant_id)->values();

        $menus = Menu::where('restaurant_id', $model->restaurant_id)
            ->with(['windows', 'branches'])
            ->withCount('categories')
            ->orderBy('position')->orderBy('id')
            ->get();

        return ApiResponse::data([
            'branch' => ['id' => (string) $model->public_id, 'name' => (string) $model->name],
            'menus' => $menus->map(fn (Menu $m): array => $this->payload($m, $sold))->values()->all(),
            // The branches the caller may give a menu to.
            'branches' => $branches->map(fn (Branch $b): array => ['id' => (string) $b->public_id, 'name' => (string) $b->name])->all(),
        ]);
    }

    /** A new, empty menu, sold at this branch to begin with. */
    public function store(Request $request, string $branch): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);

        $model = $this->writableMenuBranch($request, $branch);

        $menu = DB::transaction(function () use ($model, $validated): Menu {
            $menu = Menu::create([
                'restaurant_id' => $model->restaurant_id,
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'position' => (int) Menu::where('restaurant_id', $model->restaurant_id)->max('position') + 1,
            ]);
            $this->attach($model, $menu);

            return $menu;
        });

        $this->audit->record('menu.created', $menu, $this->user($request), after: ['name' => $menu->name, 'branch' => $model->public_id]);
        $this->cache->bump();

        return ApiResponse::data($this->payload($menu->load(['windows', 'branches']), $this->menus->menuIds($model)), status: 201);
    }

    public function update(Request $request, string $branch, string $menu): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:999'],
        ]);

        $model = $this->writableMenuBranch($request, $branch);
        $record = $this->menuOf($model, $menu);
        $before = $record->only(array_keys($validated));
        $record->forceFill($validated)->save();

        $this->audit->record('menu.updated', $record, $this->user($request), before: $before, after: $record->only(array_keys($validated)));
        $this->cache->bump();

        return ApiResponse::data($this->payload($record->load(['windows', 'branches']), $this->menus->menuIds($model)));
    }

    /**
     * Remove a menu. Refused while it is the only menu of a branch, so no
     * branch is ever left with nothing to sell by accident.
     */
    public function destroy(Request $request, string $branch, string $menu): JsonResponse
    {
        $model = $this->writableMenuBranch($request, $branch);
        $record = $this->menuOf($model, $menu);

        $onlyMenuOf = DB::table('branch_menus as mine')
            ->where('mine.menu_id', $record->id)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('branch_menus as other')
                ->join('menus', 'menus.id', '=', 'other.menu_id')
                ->whereColumn('other.branch_id', 'mine.branch_id')
                ->where('other.menu_id', '<>', $record->id)
                ->whereNull('menus.deleted_at'))
            ->exists();

        if ($onlyMenuOf) {
            throw ValidationException::withMessages(['menu' => [__('A branch sells only this menu. Give that branch another menu first.')]]);
        }

        DB::transaction(function () use ($record): void {
            DB::table('branch_menus')->where('menu_id', $record->id)->delete();
            $record->delete();
        });

        $this->audit->record('menu.deleted', $record, $this->user($request), before: ['name' => $record->name]);
        $this->cache->bump();

        return ApiResponse::data(['deleted' => true]);
    }

    /**
     * Copy a menu: sections, dishes, options, photos and serving times.
     * With for_branch, that branch moves from the original to the copy and
     * keeps its own prices and availability - its own version of the menu.
     */
    public function copy(Request $request, string $branch, string $menu): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'for_branch' => ['nullable', 'boolean'],
        ]);

        $model = $this->writableMenuBranch($request, $branch);
        $record = $this->menuOf($model, $menu);
        $name = trim((string) ($validated['name'] ?? '')) ?: __(':name (copy)', ['name' => $record->name]);

        $copy = $this->menus->copy($record, mb_substr($name, 0, 120), ($validated['for_branch'] ?? false) ? $model : null);

        $this->audit->record('menu.copied', $copy, $this->user($request), after: [
            'from' => $record->public_id, 'name' => $copy->name, 'for_branch' => ($validated['for_branch'] ?? false) ? $model->public_id : null,
        ]);
        $this->cache->bump();

        return ApiResponse::data($this->payload($copy->load(['windows', 'branches'])->loadCount('categories'), $this->menus->menuIds($model)), status: 201);
    }

    /**
     * Which branches sell this menu. Only branches the caller can reach are
     * changed; any other branch keeps its setting.
     */
    public function assign(Request $request, string $branch, string $menu): JsonResponse
    {
        $validated = $request->validate([
            'branch_ids' => ['present', 'array', 'max:200'],
            'branch_ids.*' => ['uuid'],
        ]);

        $model = $this->writableMenuBranch($request, $branch);
        $record = $this->menuOf($model, $menu);

        $reachable = app(RestaurantAccess::class)->branchesFor($this->user($request))
            ->where('restaurant_id', $model->restaurant_id)->keyBy('public_id');
        $wanted = collect($validated['branch_ids'])->unique()->values();

        if ($wanted->contains(fn (string $id): bool => ! $reachable->has($id))) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $before = $record->branches()->pluck('branches.public_id')->all();

        DB::transaction(function () use ($record, $reachable, $wanted): void {
            foreach ($reachable as $publicId => $b) {
                /** @var Branch $b */
                $sells = DB::table('branch_menus')->where('branch_id', $b->id)->where('menu_id', $record->id)->exists();

                if ($wanted->contains($publicId) && ! $sells) {
                    $this->attach($b, $record);
                } elseif (! $wanted->contains($publicId) && $sells) {
                    $others = DB::table('branch_menus')->join('menus', 'menus.id', '=', 'branch_menus.menu_id')
                        ->where('branch_menus.branch_id', $b->id)->where('branch_menus.menu_id', '<>', $record->id)
                        ->whereNull('menus.deleted_at')->exists();

                    if (! $others) {
                        throw ValidationException::withMessages(['branch_ids' => [__(':branch would have no menu left. Give it another menu first.', ['branch' => $b->name])]]);
                    }

                    DB::table('branch_menus')->where('branch_id', $b->id)->where('menu_id', $record->id)->delete();
                }
            }
        });

        $after = $record->branches()->pluck('branches.public_id')->all();
        $this->audit->record('menu.branches_changed', $record, $this->user($request), before: ['branches' => $before], after: ['branches' => $after]);
        $this->cache->bump();

        return ApiResponse::data($this->payload($record->load(['windows', 'branches']), $this->menus->menuIds($model)));
    }

    /**
     * When the whole menu is served, in each branch's own time (a
     * breakfast menu). An empty list: whenever the branch is open.
     */
    public function servingTimes(Request $request, string $branch, string $menu): JsonResponse
    {
        $validated = $request->validate([
            'windows' => ['present', 'array', 'max:42'],
            'windows.*.weekday' => ['required', 'integer', 'between:0,6'],
            'windows.*.starts_at' => ['required', 'date_format:H:i'],
            'windows.*.ends_at' => ['required', 'date_format:H:i'],
        ]);

        foreach ($validated['windows'] as $w) {
            if ($w['ends_at'] <= $w['starts_at']) {
                throw ValidationException::withMessages(['windows' => [__('The end time must be after the start time.')]]);
            }
        }

        $model = $this->writableMenuBranch($request, $branch);
        $record = $this->menuOf($model, $menu);
        $before = MenuSchedule::present($record->windows()->get());

        DB::transaction(function () use ($record, $validated): void {
            MenuAvailabilityWindow::where('menu_id', $record->id)->delete();
            foreach ($validated['windows'] as $w) {
                MenuAvailabilityWindow::create([
                    'menu_id' => $record->id,
                    'weekday' => (int) $w['weekday'],
                    'starts_at' => $w['starts_at'].':00',
                    'ends_at' => $w['ends_at'].':00',
                ]);
            }
        });

        $this->audit->record('menu.serving_times_changed', $record, $this->user($request), before: ['windows' => $before], after: ['windows' => $validated['windows']]);
        $this->cache->bump();

        return ApiResponse::data($this->payload($record->load(['windows', 'branches']), $this->menus->menuIds($model)));
    }

    /**
     * This branch's own price for a dish; null goes back to the menu price.
     * Only this branch changes: the dish, and every other branch's price,
     * stay as they are.
     */
    public function branchPrice(Request $request, string $branch, string $item): JsonResponse
    {
        $validated = $request->validate([
            'price_centimes' => ['present', 'nullable', 'integer', 'min:0', 'max:100000000'],
        ]);

        $model = $this->writableMenuBranch($request, $branch);
        $record = MenuItem::where('public_id', $item)
            ->whereHas('category', fn ($q) => $q->where('restaurant_id', $model->restaurant_id))
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $setting = BranchMenuItem::firstOrNew(['branch_id' => $model->id, 'menu_item_id' => $record->id]);
        $before = $setting->getAttribute('price_centimes');
        $setting->setAttribute('price_centimes', $validated['price_centimes']);
        $setting->save();

        // Who repriced what, where (audit NF-008).
        $this->audit->record('menu.branch_price_changed', $record, $this->user($request),
            before: ['branch' => $model->public_id, 'price_centimes' => $before],
            after: ['branch' => $model->public_id, 'price_centimes' => $validated['price_centimes']]);
        $this->cache->bump();

        return ApiResponse::data([
            'item_id' => (string) $record->public_id,
            'branch_id' => (string) $model->public_id,
            'price_centimes' => (int) $record->price_centimes,
            'branch_price_centimes' => $setting->getAttribute('price_centimes'),
            'effective_price_centimes' => BranchMenus::price($record, $setting),
        ]);
    }

    /**
     * @param  list<int>  $soldHere
     * @return array<string, mixed>
     */
    private function payload(Menu $menu, array $soldHere): array
    {
        return [
            'id' => (string) $menu->public_id,
            'name' => (string) $menu->name,
            'description' => $menu->getAttribute('description'),
            'position' => (int) $menu->position,
            'sold_here' => in_array((int) $menu->id, $soldHere, true),
            // Shared when more than one branch sells it.
            'branch_ids' => $menu->branches->pluck('public_id')->values()->all(),
            'shared' => $menu->branches->count() > 1,
            'section_count' => (int) ($menu->getAttribute('categories_count') ?? $menu->categories()->count()),
            'serving_times' => MenuSchedule::present($menu->windows),
        ];
    }

    private function attach(Branch $branch, Menu $menu): void
    {
        DB::table('branch_menus')->insertOrIgnore([
            'branch_id' => $branch->id,
            'menu_id' => $menu->id,
            'position' => (int) DB::table('branch_menus')->where('branch_id', $branch->id)->max('position') + 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function menuOf(Branch $branch, string $publicId): Menu
    {
        return Menu::where('public_id', $publicId)->where('restaurant_id', $branch->restaurant_id)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    private function writableMenuBranch(Request $request, string $publicId): Branch
    {
        $branch = $this->writableBranchFor($request, $publicId);

        // Staff run the kitchen; what is on the menu and at what price is
        // an owner's decision, as on MenuController.
        if (! $this->user($request)->hasPermissionTo(Permission::OwnerMenuManage->value)) {
            throw DomainException::of(ErrorCode::Forbidden);
        }

        return $branch;
    }
}
