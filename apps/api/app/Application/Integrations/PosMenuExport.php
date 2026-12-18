<?php

declare(strict_types=1);

namespace App\Application\Integrations;

use App\Application\Menus\MenuImages;
use App\Domain\Menus\Availability;
use App\Models\BranchMenuItem;
use App\Models\MenuAvailabilityWindow;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\PosConnection;

/**
 * The location's menu as TastyLife holds it now (GET /pos/locations/{location}/menu),
 * in the same shape a POS pushes (docs/integrations/pos-api.md, "Menu push"),
 * so a POS can map its own ids, check what a push changed, or start from it.
 *
 * Every dish is included, also those made in the restaurant portal: those
 * have `external_id` null and are left alone by a push. `id` is TastyLife's
 * own id. Availability is this branch's: `available` false with
 * `sold_out_until` for a snoozed dish, `hidden` for one off the menu here.
 */
final class PosMenuExport
{
    /** @return array<string, mixed> */
    public function export(PosConnection $connection): array
    {
        $branch = $connection->branch;
        $restaurantId = (int) $branch->restaurant_id;

        $categories = MenuCategory::query()->where('restaurant_id', $restaurantId)
            ->orderBy('position')->orderBy('id')->get();
        $items = MenuItem::query()
            ->whereIn('menu_category_id', $categories->pluck('id'))
            ->with('modifierGroups.modifiers')
            ->orderBy('position')->orderBy('id')->get();
        $settings = BranchMenuItem::query()->where('branch_id', $branch->id)
            ->whereIn('menu_item_id', $items->pluck('id'))->get()->keyBy('menu_item_id');
        $windows = MenuAvailabilityWindow::query()
            ->where(fn ($q) => $q->whereIn('menu_category_id', $categories->pluck('id'))->orWhereIn('menu_item_id', $items->pluck('id')))
            ->orderBy('weekday')->orderBy('starts_at')->get();
        $categoryRef = $categories->mapWithKeys(fn (MenuCategory $c): array => [$c->id => $c->getAttribute('external_id')]);

        $schedule = fn (string $column, int $id): array => $windows->where($column, $id)
            ->map(fn (MenuAvailabilityWindow $w): array => [
                'weekday' => (int) $w->getAttribute('weekday'),
                'starts_at' => substr((string) $w->getAttribute('starts_at'), 0, 5),
                'ends_at' => substr((string) $w->getAttribute('ends_at'), 0, 5),
            ])->values()->all();

        $groups = [];
        $itemRows = [];

        foreach ($items as $item) {
            $setting = $settings->get($item->id);
            $availability = $setting->availability ?? Availability::Available;
            $soldOutUntil = $setting?->getAttribute('out_of_stock_until');
            $groupRefs = [];

            foreach ($item->modifierGroups as $group) {
                $ref = $group->getAttribute('external_id') ?? $group->getAttribute('public_id');
                $groupRefs[] = $ref;
                $groups[$ref] ??= [
                    'external_id' => $group->getAttribute('external_id'),
                    'id' => $group->getAttribute('public_id'),
                    'name' => $group->getAttribute('name'),
                    'min_select' => (int) $group->getAttribute('min_select'),
                    'max_select' => (int) $group->getAttribute('max_select'),
                    'options' => $group->modifiers->map(fn ($option): array => [
                        'external_id' => $option->getAttribute('external_id'),
                        'id' => $option->getAttribute('public_id'),
                        'name' => $option->getAttribute('name'),
                        'price_centimes' => (int) $option->getAttribute('price_delta_centimes'),
                    ])->values()->all(),
                ];
            }

            $itemRows[] = [
                'external_id' => $item->getAttribute('external_id'),
                'id' => $item->getAttribute('public_id'),
                'category_external_id' => $categoryRef[$item->menu_category_id] ?? null,
                'name' => $item->getAttribute('name'),
                'description' => $item->getAttribute('description'),
                'price_centimes' => (int) ($setting?->getAttribute('price_centimes') ?? $item->getAttribute('price_centimes')),
                'available' => $availability === Availability::Available || ($availability === Availability::OutOfStockUntilOpen && $soldOutUntil !== null && $soldOutUntil->isPast()),
                'hidden' => $availability === Availability::Hidden,
                'sold_out_until' => $availability === Availability::OutOfStockUntilOpen ? $soldOutUntil?->toIso8601String() : null,
                'image_url' => MenuImages::url($item->getAttribute('image_path')),
                'position' => (int) $item->getAttribute('position'),
                'option_group_external_ids' => $groupRefs,
                'schedule' => $schedule('menu_item_id', (int) $item->id),
            ];
        }

        return [
            'currency' => strtoupper((string) ($branch->getAttribute('currency') ?? 'CDF')),
            'categories' => $categories->map(fn (MenuCategory $c): array => [
                'external_id' => $c->getAttribute('external_id'),
                'id' => $c->getAttribute('public_id'),
                'name' => $c->getAttribute('name'),
                'position' => (int) $c->getAttribute('position'),
                'schedule' => $schedule('menu_category_id', (int) $c->id),
            ])->values()->all(),
            'option_groups' => array_values($groups),
            'items' => $itemRows,
        ];
    }
}
