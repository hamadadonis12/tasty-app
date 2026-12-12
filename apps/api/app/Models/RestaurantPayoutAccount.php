<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Where a restaurant's statements are paid (close-out A5): a mobile money
 * number on a network, or a bank account. Same rules as a driver's
 * (DriverPayoutAccount): `details` encrypted, `label` masked, each change a
 * new row, verified by an administrator, not used before `usable_from`.
 */
class RestaurantPayoutAccount extends Model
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

    /** @return BelongsTo<Restaurant, $this> */
    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }
}
