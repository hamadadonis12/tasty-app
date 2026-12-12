<?php

declare(strict_types=1);

namespace App\Application\Menus;

use App\Models\Branch;
use App\Models\BranchMenuItem;
use App\Models\MenuCombo;
use App\Models\MenuComboItem;
use App\Models\MenuItem;
use Carbon\CarbonImmutable;

/**
 * Pricing a combo line in a cart (audit G-125).
 *
 * A combo is charged its bundle price, never the sum of its dishes. It can be
 * ordered only while every dish in it can: a combo whose burger has sold out,
 * or whose breakfast dish is not served now, is reported as unavailable just
 * like a single dish would be. Dishes that count stock are taken out of stock
 * by the combo's quantity, at the same moment as any other line.
 */
final class ComboPricer
{
    public function __construct(private readonly MenuSchedule $schedule) {}

    /**
     * @param  array<string, mixed>  $line
     * @return array{line: ?array<string, mixed>, change: ?array<string, mixed>}
     */
    public function price(Branch $branch, array $line, ?CarbonImmutable $at = null): array
    {
        $combo = MenuCombo::where('public_id', (string) $line['combo_id'])
            ->where('restaurant_id', $branch->restaurant_id)
            ->where('active', true)
            ->with(['components.item.category.windows', 'components.item.category.menu.windows', 'components.item.windows'])
            ->first();

        if ($combo === null) {
            return ['line' => null, 'change' => [
                'type' => 'removed',
                'item' => (string) $line['combo_id'],
                'detail' => __('This combo is no longer on the menu.'),
            ]];
        }

        $quantity = max(1, min(50, (int) ($line['quantity'] ?? 1)));
        $components = $combo->getRelationValue('components');

        $itemIds = $components->pluck('menu_item_id')->all();
        $settings = BranchMenuItem::where('branch_id', $branch->id)
            ->whereIn('menu_item_id', $itemIds)
            ->get()
            ->keyBy('menu_item_id');

        $stock = [];
        $snapshot = [];
        // A combo is sold where every dish in it is on the branch's menus
        // (restaurant ops, item 4).
        $menuIds = app(BranchMenus::class)->menuIds($branch);

        foreach ($components as $component) {
            /** @var MenuComboItem $component */
            $item = $component->getRelationValue('item');
            $setting = $settings->get($component->getAttribute('menu_item_id'));
            $needed = (int) $component->getAttribute('quantity') * $quantity;

            $unavailable = ! $item instanceof MenuItem
                || $item->trashed()
                || ! in_array((int) $item->getRelationValue('category')?->getAttribute('menu_id'), $menuIds, true)
                || ($setting !== null && ! $setting->isOrderable())
                || ($setting !== null && $setting->stock_count !== null && $setting->stock_count < $needed)
                || ! $this->schedule->isServedNow($item, $branch, $at);

            if ($unavailable) {
                return ['line' => null, 'change' => [
                    'type' => 'unavailable',
                    'item' => (string) $combo->getAttribute('name'),
                    'detail' => __('Something in this combo is not available right now.'),
                ]];
            }

            if ($setting !== null && $setting->stock_count !== null) {
                $stock[] = ['menu_item_id' => (int) $item->getKey(), 'quantity' => $needed];
            }

            $snapshot[] = [
                'item_id' => (string) $item->getAttribute('public_id'),
                'menu_item_id' => (int) $item->getKey(),
                'name' => (string) $item->getAttribute('name'),
                'quantity' => (int) $component->getAttribute('quantity'),
            ];
        }

        if ($snapshot === []) {
            return ['line' => null, 'change' => [
                'type' => 'removed',
                'item' => (string) $combo->getAttribute('name'),
                'detail' => __('This combo is no longer on the menu.'),
            ]];
        }

        $unit = (int) $combo->getAttribute('price_centimes');

        return ['change' => null, 'line' => [
            'item_id' => null,
            'combo_id' => (string) $combo->getAttribute('public_id'),
            'name' => (string) $combo->getAttribute('name'),
            'quantity' => $quantity,
            'unit_price_centimes' => $unit,
            'line_total_centimes' => $unit * $quantity,
            'notes' => isset($line['notes']) ? mb_substr((string) $line['notes'], 0, 255) : null,
            'modifiers' => [],
            'components' => array_map(fn (array $c): array => [
                'item_id' => $c['item_id'], 'name' => $c['name'], 'quantity' => $c['quantity'],
            ], $snapshot),
            '_model_id' => null,
            '_combo_model_id' => (int) $combo->getKey(),
            '_components' => $snapshot,
            '_tracks_stock' => false,
            '_stock' => $stock,
            '_modifier_models' => [],
        ]];
    }
}
