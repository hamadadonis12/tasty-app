<?php

declare(strict_types=1);

namespace App\Application\Menus;

use App\Models\Branch;
use App\Models\BranchMenuItem;
use App\Models\MenuCombo;
use App\Models\MenuComboItem;
use App\Models\MenuItem;

/**
 * What a combo saves compared with buying its dishes one by one (staging
 * report, S4).
 *
 * A combo once cost 90 000 FC for 54 000 FC of food and the app said nothing.
 * The owner portal now refuses such a price unless the owner confirms it, and
 * the customer menu carries the separate total and the saving so the app can
 * show "Save 6 000 FC". At a branch, each dish counts at that branch's own
 * price, as the customer would pay it.
 */
final class ComboSaving
{
    /**
     * @param  iterable<array{0: MenuItem, 1: int}>  $parts  each dish and how many
     * @param  array<int, BranchMenuItem>  $settings  the branch's own prices, by dish id
     */
    public static function separateTotal(iterable $parts, array $settings = []): int
    {
        $total = 0;
        foreach ($parts as [$item, $quantity]) {
            $total += BranchMenus::price($item, $settings[(int) $item->getKey()] ?? null) * max(1, $quantity);
        }

        return $total;
    }

    /**
     * The combo's separate total and saving, at a branch's prices when one
     * is given. Expects components.item loaded.
     *
     * @return array{separate_price_centimes: int, saving_centimes: int}
     */
    public static function of(MenuCombo $combo, ?Branch $branch = null): array
    {
        $components = $combo->getRelationValue('components') ?? collect();
        $parts = [];
        foreach ($components as $component) {
            /** @var MenuComboItem $component */
            $item = $component->getRelationValue('item');
            if ($item instanceof MenuItem) {
                $parts[] = [$item, (int) $component->getAttribute('quantity')];
            }
        }

        $settings = [];
        if ($branch !== null && $parts !== []) {
            $settings = BranchMenuItem::where('branch_id', $branch->getKey())
                ->whereIn('menu_item_id', array_map(fn (array $p): int => (int) $p[0]->getKey(), $parts))
                ->get()->keyBy('menu_item_id')->all();
        }

        $separate = self::separateTotal($parts, $settings);

        return [
            'separate_price_centimes' => $separate,
            'saving_centimes' => max(0, $separate - (int) $combo->getAttribute('price_centimes')),
        ];
    }
}
