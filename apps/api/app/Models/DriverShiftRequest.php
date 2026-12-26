<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\DriverShiftRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** A driver's ask to swap a shift or take a day off; the delivery company decides. */
class DriverShiftRequest extends Model
{
    /** @use HasFactory<DriverShiftRequestFactory> */
    use HasFactory;

    public const SWAP = 'swap';

    public const DAY_OFF = 'day_off';

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    public const WITHDRAWN = 'withdrawn';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->setAttribute('public_id', $m->getAttribute('public_id') ?? (string) Str::uuid()));
    }

    protected function casts(): array
    {
        return ['day' => 'date', 'decided_at' => 'datetime'];
    }

    /** @return BelongsTo<Driver, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    /** @return BelongsTo<DriverShift, $this> */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(DriverShift::class, 'driver_shift_id');
    }
}
