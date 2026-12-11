<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A priced cart, held for a few minutes (audit G-119).
 *
 * @property int $id
 * @property string $public_id
 * @property ?int $customer_id
 * @property int $branch_id
 * @property string $fulfilment
 * @property ?string $dropoff_cell
 * @property string $cart_hash
 * @property string $menu_hash
 * @property array<string, mixed> $pricing
 * @property int $total_centimes
 * @property Carbon $expires_at
 * @property ?int $order_id
 */
class OrderQuote extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $quote) => $quote->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'pricing' => 'array',
            'total_centimes' => 'integer',
            'expires_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withTrashed();
    }

    public function isExpired(): bool
    {
        return $this->expires_at->lte(now());
    }
}
