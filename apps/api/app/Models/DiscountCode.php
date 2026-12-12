<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A code a customer types at checkout for money off, with limits (audit G-127).
 */
class DiscountCode extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->setAttribute('public_id', $m->getAttribute('public_id') ?? (string) Str::uuid()));
    }

    protected function casts(): array
    {
        return [
            'percent_bps' => 'integer',
            'amount_minor' => 'integer',
            'min_subtotal_minor' => 'integer',
            'max_discount_minor' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'max_uses_total' => 'integer',
            'max_uses_per_customer' => 'integer',
            'first_order_only' => 'boolean',
            'active' => 'boolean',
            'advertised' => 'boolean',
            'uses_count' => 'integer',
            'budget_minor' => 'integer',
            'spent_minor' => 'integer',
            'restaurant_share_bps' => 'integer',
            'max_previous_orders' => 'integer',
            'lapsed_days' => 'integer',
        ];
    }

    /** @return BelongsTo<Restaurant, $this> */
    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }

    /** @return BelongsTo<City, $this> */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /**
     * The one customer the code was given to, when it was (plan A2).
     *
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<VoucherBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(VoucherBatch::class, 'voucher_batch_id');
    }

    /** @return HasMany<DiscountRedemption, $this> */
    public function redemptions(): HasMany
    {
        return $this->hasMany(DiscountRedemption::class);
    }
}
