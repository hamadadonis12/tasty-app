<?php

declare(strict_types=1);

namespace App\Application\Menus;

use App\Application\Realtime\EventBus;
use App\Application\Restaurants\BranchSchedule;
use App\Domain\Menus\Availability;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\BranchMenuItem;
use App\Models\MenuItem;
use Illuminate\Support\Facades\DB;

/**
 * Changing what a branch can currently sell.
 *
 * Availability saves immediately rather than staging, because it is the one
 * edit a kitchen makes mid-service with their hands full - and because it is
 * reversible, which is what makes an immediate save safe to offer Undo on.
 */
final class AvailabilityService
{
    public function __construct(
        private readonly BranchSchedule $schedule,
        private readonly EventBus $events,
    ) {}

    public function set(
        Branch $branch,
        MenuItem $item,
        Availability $availability,
    ): BranchMenuItem {
        return DB::transaction(function () use ($branch, $item, $availability): BranchMenuItem {
            $setting = BranchMenuItem::firstOrNew([
                'branch_id' => $branch->id,
                'menu_item_id' => $item->id,
            ]);

            $setting->availability = $availability;

            /*
             * The hold is resolved to a concrete instant now, not evaluated
             * later.
             *
             * If it were recomputed on read, an owner changing next week's
             * opening hours would silently move when today's sold-out burger
             * comes back. Pinning it at the moment of the decision means the
             * answer cannot drift underneath them.
             *
             * A branch with no next opening - shut indefinitely - gets a null
             * deadline, and isOrderable() treats that as "not until someone
             * says so" rather than "immediately".
             *
             * openingAfterCurrentService, not nextOpeningAt: an item marked
             * sold out at 20:00 while the kitchen is still serving must come
             * back tomorrow morning, and nextOpeningAt would answer "now" and
             * expire the hold on the spot.
             */
            $setting->out_of_stock_until = $availability === Availability::OutOfStockUntilOpen
                ? $this->schedule->openingAfterCurrentService($branch)?->toMutable()
                : null;

            $setting->save();

            $this->events->restaurantAvailabilityChanged($branch);

            return $setting->fresh();
        });
    }

    /**
     * Set the count a branch holds.
     *
     * With $expected - the number the owner was looking at - the save is
     * refused if orders have changed it since (audit G-172). Overwriting
     * blindly put back portions that had already been sold, so the menu
     * offered food that was gone. The row is created race-free and locked
     * for the check.
     */
    public function setStock(Branch $branch, MenuItem $item, ?int $count, ?int $threshold = null, ?int $expected = null, bool $checkExpected = false): BranchMenuItem
    {
        return DB::transaction(function () use ($branch, $item, $count, $threshold, $expected, $checkExpected): BranchMenuItem {
            DB::table('branch_menu_items')->insertOrIgnore([
                'branch_id' => $branch->id,
                'menu_item_id' => $item->id,
                'availability' => Availability::Available->value,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $setting = BranchMenuItem::where('branch_id', $branch->id)
                ->where('menu_item_id', $item->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($checkExpected && $setting->stock_count !== $expected) {
                throw DomainException::of(ErrorCode::StockChanged, [
                    'current_stock_count' => $setting->stock_count,
                ]);
            }

            $setting->stock_count = $count;

            if ($threshold !== null) {
                $setting->low_stock_threshold = $threshold;
            }

            // A new row starts available. Written through setAttribute so the
            // enum cast applies; Larastan types the bare property as the column.
            if ($setting->getAttribute('availability') === null) {
                $setting->setAttribute('availability', Availability::Available);
            }
            $setting->save();

            return $setting->fresh();
        });
    }
}
