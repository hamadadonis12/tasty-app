<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Where a driver's earnings are paid (tracker G-121): a mobile money number
 * on a network, or a bank account.
 *
 * `details` is encrypted with the app's key and never queried by value;
 * `label` is the masked form shown everywhere else. Each change is a new
 * row: pending until an administrator verifies it, and not used for a
 * payout before `usable_from` (24 hours after the change at the earliest).
 */
class DriverPayoutAccount extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['details'];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'details' => 'encrypted:array',
            'submitted_at' => 'datetime',
            'verified_at' => 'datetime',
            'rejected_at' => 'datetime',
            'usable_from' => 'datetime',
        ];
    }

    /** @return BelongsTo<Driver, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }
}
