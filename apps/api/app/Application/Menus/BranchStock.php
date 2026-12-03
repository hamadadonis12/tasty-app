<?php

declare(strict_types=1);

namespace App\Application\Menus;

use App\Application\Customers\CatalogueCache;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use Illuminate\Support\Facades\DB;

/**
 * A branch's stock of each menu item: the only code that changes
 * branch_menu_items.stock_count (audit NF-055).
 *
 * Order placement and cancellation used to update the menu module's table
 * themselves. They ask here now, so the menu module owns its table and a
 * future catalogue service can take these two calls over unchanged.
 */
final class BranchStock
{
    /**
     * Takes the ordered quantities out of stock, or refuses the whole order.
     *
     * One conditional statement per line: a row is only decremented if it
     * still holds enough, so the check and the write cannot come apart. Two
     * customers racing for the last portion produce one success and one
     * refusal, and the refusal rolls back the order with it - never a
     * half-placed order for stock that was not there.
     *
     * @param  list<array{menu_item_id: int, item_id: string, name: string, quantity: int}>  $lines
     *                                                                                               only the lines whose item the branch counts
     *
     * @throws DomainException ITEM_UNAVAILABLE when any line is short
     */
    public function take(int $branchId, array $lines): void
    {
        $short = [];

        foreach ($lines as $line) {
            $quantity = $line['quantity'];

            $updated = DB::table('branch_menu_items')
                ->where('branch_id', $branchId)
                ->where('menu_item_id', $line['menu_item_id'])
                ->where('stock_count', '>=', $quantity)
                ->update([
                    'stock_count' => DB::raw('stock_count - '.$quantity),
                    'updated_at' => now(),
                ]);

            /*
             * The one stock change a guest's menu shows: the last one sold.
             *
             * A query-builder update fires no model event, so the cached menu
             * would keep offering it for up to five minutes. Only a sell-out
             * invalidates - bumping on every sale would empty every cached
             * menu on every order during a rush.
             */
            if ($updated > 0) {
                $soldOut = DB::table('branch_menu_items')
                    ->where('branch_id', $branchId)
                    ->where('menu_item_id', $line['menu_item_id'])
                    ->where('stock_count', '<=', 0)
                    ->exists();

                if ($soldOut) {
                    DB::afterCommit(fn () => app(CatalogueCache::class)->bump());
                }

                continue;
            }

            $short[] = [
                'item_id' => $line['item_id'],
                'name' => $line['name'],
                'requested' => $quantity,
                'available' => (int) (DB::table('branch_menu_items')
                    ->where('branch_id', $branchId)
                    ->where('menu_item_id', $line['menu_item_id'])
                    ->value('stock_count') ?? 0),
            ];
        }

        if ($short !== []) {
            throw DomainException::of(ErrorCode::ItemUnavailable, [
                'hint' => 'stock_changed',
                'items' => $short,
            ], __('Someone else took the last of something in your order.'));
        }
    }

    /**
     * Puts quantities back on the branch's shelf. Only rows that count stock
     * are touched (a null stock_count means the branch does not count that
     * item).
     *
     * @param  array<int, int>  $quantities  menu item id => quantity
     * @return int how many items were put back
     */
    public function giveBack(int $branchId, array $quantities): int
    {
        $returned = 0;

        foreach ($quantities as $menuItemId => $quantity) {
            $returned += DB::table('branch_menu_items')
                ->where('branch_id', $branchId)
                ->where('menu_item_id', $menuItemId)
                ->whereNotNull('stock_count')
                ->update([
                    'stock_count' => DB::raw('stock_count + '.(int) $quantity),
                    'updated_at' => now(),
                ]);
        }

        // A sold-out item may be orderable again; guests' cached menus must
        // see that. After the commit, so a rolled-back cancel changes nothing.
        if ($returned > 0) {
            DB::afterCommit(fn () => app(CatalogueCache::class)->bump());
        }

        return $returned;
    }
}
