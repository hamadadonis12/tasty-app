<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Identity papers. Never exposed to a restaurant user, and visible to an
 * administrator only with the separate drivers.kyc.review permission.
 */
class DriverDocument extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        // A calendar day in Kinshasa, not an instant (audit G-121).
        return ['reviewed_at' => 'datetime', 'expires_on' => 'date:Y-m-d'];
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }
}
