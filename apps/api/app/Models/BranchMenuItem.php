<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Menus\Availability;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What one branch can currently sell of one item.
 */
class BranchMenuItem extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'availability' => Availability::class,
            'out_of_stock_until' => 'datetime',
            'stock_count' => 'integer',
            'low_stock_threshold' => 'integer',
            // This branch's own price; null sells at the menu price.
            'price_centimes' => 'integer',
        ];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withTrashed();
    }

    /** @return BelongsTo<MenuItem, $this> */
    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class)->withTrashed();
    }

    /**
     * Whether a customer can order this right now.
     *
     * An out-of-stock-until-open item comes back by itself: once the branch's
     * next opening has passed, the hold has expired and the item is orderable
     * again without anyone touching it. That is the whole point of the state -
     * an owner who runs out of buns at 20:00 should not have to remember to
     * switch it back on at 08:00.
     */
    public function isOrderable(): bool
    {
        if ($this->availability === Availability::Hidden) {
            return false;
        }

        if ($this->availability === Availability::OutOfStockUntilOpen) {
            if ($this->out_of_stock_until === null || $this->out_of_stock_until->isFuture()) {
                return false;
            }
        }

        // A null stock_count means the branch does not count this item, not
        // that it has none.
        return $this->stock_count === null || $this->stock_count > 0;
    }

    public function isLowOnStock(): bool
    {
        return $this->stock_count !== null
            && $this->low_stock_threshold !== null
            && $this->stock_count <= $this->low_stock_threshold;
    }

    public function effectiveAvailability(): Availability
    {
        if ($this->availability === Availability::OutOfStockUntilOpen
            && $this->out_of_stock_until !== null
            && $this->out_of_stock_until->isPast()) {
            return Availability::Available;
        }

        return $this->availability;
    }
}
