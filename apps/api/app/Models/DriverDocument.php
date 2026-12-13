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
 *
 * @property ?string $file_path null once the file is deleted (G-71)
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
        return [
            'reviewed_at' => 'datetime',
            'file_removed_at' => 'datetime',
            // First opened by a reviewer (staging report, S7).
            'opened_at' => 'datetime',
            // A calendar day in Kinshasa, not an instant (audit G-121).
            'expires_on' => 'date:Y-m-d',
            // Encrypted with the app's key (audit G-71): the path names the
            // driver. Never queried by value. Null once the file is deleted.
            'file_path' => 'encrypted',
        ];
    }

    /** @return BelongsTo<Driver, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }
}
