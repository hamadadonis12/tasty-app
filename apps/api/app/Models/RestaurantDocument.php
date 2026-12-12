<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A paper a restaurant sends before it may go live (close-out A5): RCCM,
 * Id.Nat, NIF, the owner's identity document, a health permit.
 *
 * Shown only to the restaurant's owner and to administrators allowed to
 * decide on restaurants; every opening of the file is audited.
 *
 * @property ?string $file_path null once the file is deleted
 */
class RestaurantDocument extends Model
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
            // A calendar day in Kinshasa, not an instant.
            'expires_on' => 'date:Y-m-d',
            // The path names the restaurant: encrypted, never queried by value.
            'file_path' => 'encrypted',
        ];
    }

    /** @return BelongsTo<Restaurant, $this> */
    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }
}
