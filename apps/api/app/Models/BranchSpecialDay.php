<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A date with its own opening hours, or closed all day (restaurant ops,
 * item 1): a public holiday, a private event, longer hours for a match.
 *
 * It replaces the weekly hours for that date only, for all orders or for
 * one channel. Several rows on the same date are several slots.
 *
 * @property Carbon $date
 */
class BranchSpecialDay extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $d) => $d->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return ['date' => 'date', 'closed' => 'boolean'];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withTrashed();
    }
}
