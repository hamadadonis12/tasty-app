<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Domain\Orders\OrderStatus;
use App\Models\Customer;
use App\Models\OrderItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * "Your usual" on the customer app's Home: the dishes this customer orders
 * again and again, so one tap puts one back in the bag.
 *
 * Read from their own delivered orders of the last few months. The same
 * dish with the same options from the same branch counts as one; a dish
 * counts once per order, however many were in it. Only dishes ordered at
 * least twice: once is "Order again", not a habit.
 */
final class UsualDishes
{
    /** How far back to look. */
    public const DAYS = 180;

    /** The most order lines read, newest first. */
    private const LINES_READ = 600;

    /**
     * @return list<array{item_id: string, name: string, branch_id: string, restaurant_id: ?string, restaurant: ?string, modifiers: list<array{id: string, name: string}>, quantity: int, times_ordered: int, last_ordered_at: ?string, unit_price_centimes: int, currency: string}>
     */
    public function for(Customer $customer, int $limit = 10, int $minimumOrders = 2): array
    {
        $lines = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.customer_id', $customer->id)
            ->where('orders.status', OrderStatus::Delivered->value)
            ->where('orders.placed_at', '>=', Carbon::now()->subDays(self::DAYS))
            ->whereNotNull('order_items.menu_item_id')
            ->with('modifiers')
            ->orderByDesc('orders.placed_at')
            ->orderByDesc('order_items.id')
            ->limit(self::LINES_READ)
            ->get([
                'order_items.*',
                'orders.branch_id as order_branch_id',
                'orders.placed_at as order_placed_at',
                'orders.currency as order_currency',
                'orders.restaurant_name as order_restaurant_name',
            ]);

        /** @var array<string, array{menu_item_id: int, branch_id: int, modifier_ids: list<int>, modifier_names: list<string>, name: string, orders: array<int, true>, quantity: int, last: ?string, unit: int, currency: string, restaurant: ?string}> $groups */
        $groups = [];
        foreach ($lines as $line) {
            $modifierIds = [];
            $modifierNames = [];
            foreach ($line->modifiers as $modifier) {
                if ($modifier->menu_item_modifier_id === null) {
                    // An option since removed: this dish cannot be had the
                    // same way any more.
                    continue 2;
                }
                $modifierIds[] = (int) $modifier->menu_item_modifier_id;
                $modifierNames[] = (string) $modifier->name;
            }
            $sorted = $modifierIds;
            sort($sorted);
            $key = $line->getAttribute('order_branch_id').'|'.$line->menu_item_id.'|'.implode(',', $sorted);

            // Newest first, so the first line seen gives the name, the price
            // and the quantity the customer last chose.
            $groups[$key] ??= [
                'menu_item_id' => (int) $line->menu_item_id,
                'branch_id' => (int) $line->getAttribute('order_branch_id'),
                'modifier_ids' => $modifierIds,
                'modifier_names' => $modifierNames,
                'name' => (string) $line->name,
                'orders' => [],
                'quantity' => (int) $line->quantity,
                'last' => $line->getAttribute('order_placed_at') === null ? null : Carbon::parse((string) $line->getAttribute('order_placed_at'))->toIso8601String(),
                'unit' => (int) $line->unit_price_centimes,
                'currency' => (string) ($line->getAttribute('order_currency') ?? 'CDF'),
                'restaurant' => $line->getAttribute('order_restaurant_name'),
            ];
            $groups[$key]['orders'][(int) $line->order_id] = true;
        }

        $groups = array_filter($groups, fn (array $g): bool => count($g['orders']) >= $minimumOrders);
        if ($groups === []) {
            return [];
        }

        // Most often first, then the most recent.
        usort($groups, fn (array $a, array $b): int => [count($b['orders']), $b['last'] ?? ''] <=> [count($a['orders']), $a['last'] ?? '']);

        // The menu's own ids (TL-060's rule): a dish or a branch since
        // removed is left out rather than offered and then refused.
        $itemIds = DB::table('menu_items')->whereIn('id', array_column($groups, 'menu_item_id'))->whereNull('deleted_at')->pluck('public_id', 'id');
        $modifierIds = DB::table('menu_item_modifiers')
            ->whereIn('id', array_merge(...array_map(fn (array $g): array => $g['modifier_ids'], $groups)) ?: [0])
            ->pluck('public_id', 'id');
        $branches = DB::table('branches')
            ->join('restaurants', 'restaurants.id', '=', 'branches.restaurant_id')
            ->whereIn('branches.id', array_column($groups, 'branch_id'))
            ->whereNull('branches.deleted_at')
            ->get(['branches.id', 'branches.public_id', 'restaurants.public_id as restaurant_public_id', 'restaurants.name as restaurant_name'])
            ->keyBy('id');

        $dishes = [];
        foreach ($groups as $g) {
            $item = $itemIds[$g['menu_item_id']] ?? null;
            $branch = $branches[$g['branch_id']] ?? null;
            if ($item === null || $branch === null) {
                continue;
            }
            $modifiers = [];
            foreach ($g['modifier_ids'] as $i => $id) {
                $public = $modifierIds[$id] ?? null;
                if ($public === null) {
                    continue 2;
                }
                $modifiers[] = ['id' => (string) $public, 'name' => $g['modifier_names'][$i]];
            }

            $dishes[] = [
                'item_id' => (string) $item,
                'name' => $g['name'],
                'branch_id' => (string) $branch->public_id,
                'restaurant_id' => $branch->restaurant_public_id === null ? null : (string) $branch->restaurant_public_id,
                'restaurant' => $g['restaurant'] ?? ($branch->restaurant_name === null ? null : (string) $branch->restaurant_name),
                'modifiers' => $modifiers,
                'quantity' => max(1, $g['quantity']),
                'times_ordered' => count($g['orders']),
                'last_ordered_at' => $g['last'],
                // What it cost then, for the card only; today's price comes
                // from the menu when it goes in the bag.
                'unit_price_centimes' => $g['unit'],
                'currency' => $g['currency'],
            ];

            if (count($dishes) >= $limit) {
                break;
            }
        }

        return $dishes;
    }
}
