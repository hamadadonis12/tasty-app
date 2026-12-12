<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One trading window. A branch that closes between lunch and dinner has two
 * rows for that weekday, which is why this is not a pair of columns on
 * branches.
 *
 * channel is all, delivery or pickup. A channel with no rows of its own
 * follows the rows for all orders (restaurant ops, item 1).
 */
class BranchHour extends Model
{
    use HasFactory;

    public const ALL = 'all';

    public const DELIVERY = 'delivery';

    public const PICKUP = 'pickup';

    public const CHANNELS = [self::ALL, self::DELIVERY, self::PICKUP];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['weekday' => 'integer'];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withTrashed();
    }
}
