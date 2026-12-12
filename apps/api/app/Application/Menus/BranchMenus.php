<?php

declare(strict_types=1);

namespace App\Application\Menus;

use App\Models\Branch;
use App\Models\BranchMenuItem;
use App\Models\Menu;
use App\Models\MenuAvailabilityWindow;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemModifier;
use App\Models\MenuItemModifierGroup;
use App\Models\MenuItemPhoto;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Which menus a branch sells, and at what price (restaurant ops, item 4).
 *
 * A restaurant has one or more menus. Each branch is given some of them; a
 * menu given to several branches is shared, so an edit to it changes every
 * one of them. What a single branch may change on its own - its price for a
 * dish, whether the dish is available - lives in branch_menu_items.
 *
 * Every question "is this dish sold at this branch, and for how much" goes
 * through here: the customer menu, search, the basket check (and so the
 * locked quote and the order) and the owner portal.
 */
final class BranchMenus
{
    /**
     * The restaurant's first menu, created as "Main menu" and given to its
     * branches that have none when the restaurant has no menu yet.
     *
     * Sections created by code written before menus existed land here.
     */
    public function defaultMenu(int $restaurantId): Menu
    {
        $menu = Menu::where('restaurant_id', $restaurantId)->orderBy('position')->orderBy('id')->first();

        if ($menu !== null) {
            return $menu;
        }

        return DB::transaction(function () use ($restaurantId): Menu {
            // Two first sections at once must not make two "Main menu"s.
            DB::table('restaurants')->where('id', $restaurantId)->lockForUpdate()->first(['id']);

            $menu = Menu::where('restaurant_id', $restaurantId)->orderBy('position')->orderBy('id')->first()
                ?? Menu::create(['restaurant_id' => $restaurantId, 'name' => 'Main menu', 'position' => 0]);

            foreach (Branch::withTrashed()->where('restaurant_id', $restaurantId)->pluck('id') as $branchId) {
                $this->attachIfNone((int) $branchId, (int) $menu->id);
            }

            return $menu;
        });
    }

    /** A branch with no menu sells the restaurant's first one, if it has one. */
    public function giveDefaultMenu(Branch $branch): void
    {
        $menu = Menu::where('restaurant_id', $branch->restaurant_id)->orderBy('position')->orderBy('id')->first();

        if ($menu !== null) {
            $this->attachIfNone((int) $branch->id, (int) $menu->id);
        }
    }

    /** @return list<int> the ids of the menus this branch sells */
    public function menuIds(Branch $branch): array
    {
        return DB::table('branch_menus')
            ->join('menus', 'menus.id', '=', 'branch_menus.menu_id')
            ->where('branch_menus.branch_id', $branch->id)
            ->where('menus.restaurant_id', $branch->restaurant_id)
            ->whereNull('menus.deleted_at')
            ->orderBy('branch_menus.position')
            ->orderBy('menus.position')
            ->orderBy('menus.id')
            ->pluck('menus.id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * The sections this branch sells, in menu order then section order.
     *
     * @return Builder<MenuCategory>
     */
    public function categories(Branch $branch): Builder
    {
        $ids = $this->menuIds($branch);
        $order = $ids === [] ? 'menu_categories.id' : 'array_position(array['.implode(',', $ids).']::bigint[], menu_categories.menu_id)';

        return MenuCategory::query()
            ->where('menu_categories.restaurant_id', $branch->restaurant_id)
            ->whereIn('menu_categories.menu_id', $ids)
            ->orderByRaw($order)
            ->orderBy('menu_categories.position')
            ->orderBy('menu_categories.id')
            ->select('menu_categories.*');
    }

    /**
     * Limits a dish query to dishes on this branch's menus.
     *
     * @param  Builder<MenuItem>  $query
     * @return Builder<MenuItem>
     */
    public function onBranch(Builder $query, Branch $branch): Builder
    {
        $ids = $this->menuIds($branch);

        return $query->whereHas('category', fn ($q) => $q
            ->where('restaurant_id', $branch->restaurant_id)
            ->whereIn('menu_id', $ids));
    }

    /** Whether this dish is on one of the branch's menus. */
    public function sells(Branch $branch, MenuItem $item): bool
    {
        return $this->onBranch(MenuItem::query()->whereKey($item->getKey()), $branch)->exists();
    }

    /** What the branch charges for the dish: its own price, or the menu's. */
    public static function price(MenuItem $item, ?BranchMenuItem $setting): int
    {
        $own = $setting?->getAttribute('price_centimes');

        return $own === null ? (int) $item->price_centimes : (int) $own;
    }

    /**
     * A copy of a menu: its sections, dishes, options, photos and serving
     * times. With $forBranch, that branch is moved from the original to the
     * copy and keeps its own prices and availability on the copied dishes -
     * "give this branch its own version of the menu".
     */
    public function copy(Menu $menu, string $name, ?Branch $forBranch = null): Menu
    {
        $copied = [];

        $copy = DB::transaction(function () use ($menu, $name, $forBranch, &$copied): Menu {
            $copy = Menu::create([
                'restaurant_id' => $menu->restaurant_id,
                'name' => $name,
                'description' => $menu->getAttribute('description'),
                'position' => (int) Menu::where('restaurant_id', $menu->restaurant_id)->max('position') + 1,
            ]);

            foreach ($menu->windows()->get() as $window) {
                $this->copyWindow($window, ['menu_id' => $copy->id]);
            }

            $categories = MenuCategory::where('menu_id', $menu->id)
                ->with(['windows', 'items.windows', 'items.photos', 'items.modifierGroups.modifiers'])
                ->orderBy('position')->get();

            foreach ($categories as $category) {
                $newCategory = $category->replicate(['public_id', 'menu_id']);
                $newCategory->setAttribute('menu_id', $copy->id);
                $newCategory->save();

                foreach ($category->windows as $window) {
                    $this->copyWindow($window, ['menu_category_id' => $newCategory->id]);
                }

                foreach ($category->items as $item) {
                    $newItem = $item->replicate(['public_id', 'menu_category_id', 'image_path']);
                    $newItem->setAttribute('menu_category_id', $newCategory->id);
                    $newItem->setAttribute('image_path', $this->copyFile($item->image_path));
                    $newItem->save();
                    $copied[(int) $item->id] = (int) $newItem->id;

                    foreach ($item->windows as $window) {
                        $this->copyWindow($window, ['menu_item_id' => $newItem->id]);
                    }

                    foreach ($item->photos as $photo) {
                        /** @var MenuItemPhoto $photo */
                        $path = $this->copyFile((string) $photo->getAttribute('path'));
                        if ($path !== null) {
                            $newPhoto = $photo->replicate(['public_id', 'menu_item_id', 'path']);
                            $newPhoto->setAttribute('menu_item_id', $newItem->id);
                            $newPhoto->setAttribute('path', $path);
                            $newPhoto->save();
                        }
                    }

                    foreach ($item->modifierGroups as $group) {
                        /** @var MenuItemModifierGroup $group */
                        $newGroup = $group->replicate(['public_id', 'menu_item_id']);
                        $newGroup->setAttribute('menu_item_id', $newItem->id);
                        $newGroup->save();

                        foreach ($group->modifiers as $modifier) {
                            /** @var MenuItemModifier $modifier */
                            $newModifier = $modifier->replicate(['public_id', 'menu_item_modifier_group_id']);
                            $newModifier->setAttribute('menu_item_modifier_group_id', $newGroup->id);
                            $newModifier->save();
                        }
                    }
                }
            }

            if ($forBranch !== null) {
                $position = (int) (DB::table('branch_menus')->where('branch_id', $forBranch->id)->where('menu_id', $menu->id)->value('position') ?? 0);
                DB::table('branch_menus')->where('branch_id', $forBranch->id)->where('menu_id', $menu->id)->delete();
                DB::table('branch_menus')->insertOrIgnore([
                    'branch_id' => $forBranch->id, 'menu_id' => $copy->id, 'position' => $position,
                    'created_at' => now(), 'updated_at' => now(),
                ]);

                foreach (BranchMenuItem::where('branch_id', $forBranch->id)->whereIn('menu_item_id', array_keys($copied))->get() as $setting) {
                    $new = $setting->replicate(['menu_item_id']);
                    $new->setAttribute('menu_item_id', $copied[(int) $setting->getAttribute('menu_item_id')]);
                    $new->save();
                }
            }

            return $copy;
        });

        return $copy;
    }

    private function attachIfNone(int $branchId, int $menuId): void
    {
        if (! DB::table('branch_menus')->where('branch_id', $branchId)->exists()) {
            DB::table('branch_menus')->insertOrIgnore([
                'branch_id' => $branchId, 'menu_id' => $menuId, 'position' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** @param array<string, int> $owner */
    private function copyWindow(MenuAvailabilityWindow $window, array $owner): void
    {
        MenuAvailabilityWindow::create([
            'menu_category_id' => null,
            'menu_item_id' => null,
            'menu_id' => null,
            ...$owner,
            'weekday' => $window->getAttribute('weekday'),
            'starts_at' => $window->getAttribute('starts_at'),
            'ends_at' => $window->getAttribute('ends_at'),
        ]);
    }

    /**
     * A copy of a picture under a new name, so replacing the copy's picture
     * later cannot delete the original's file. Null when there is none or it
     * could not be copied.
     */
    private function copyFile(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        try {
            $disk = Storage::disk('menu_images');
            if (! $disk->exists($path)) {
                return null;
            }
            $extension = pathinfo($path, PATHINFO_EXTENSION);
            $target = trim(dirname($path), '.').'/'.Str::uuid().($extension === '' ? '' : '.'.$extension);
            $target = ltrim($target, '/');

            return $disk->copy($path, $target) ? $target : null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
