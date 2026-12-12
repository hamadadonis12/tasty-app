<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Many single-use discount codes made at once, sharing one set of rules
 * (close-out: vouchers). Owned by the Customers module, with discount codes.
 */
final class VoucherBatch extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        self::creating(fn (self $m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return ['quantity' => 'integer'];
    }

    /** @return HasMany<DiscountCode, $this> */
    public function codes(): HasMany
    {
        return $this->hasMany(DiscountCode::class);
    }
}
