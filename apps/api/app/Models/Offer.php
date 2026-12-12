<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Promotions\OfferKind;
use App\Domain\Promotions\OfferReview;
use App\Domain\Promotions\OfferScope;
use App\Domain\Promotions\PromotionState;
use Database\Factories\OfferFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A discount a restaurant runs and pays for itself (restaurant portal,
 * "Offers"). See App\Application\Promotions\OfferPricing for how it is
 * applied at checkout.
 */
class Offer extends Model
{
    /** @use HasFactory<OfferFactory> */
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->setAttribute('public_id', $m->getAttribute('public_id') ?? (string) Str::uuid()));
    }

    protected function casts(): array
    {
        return [
            'kind' => OfferKind::class,
            'scope' => OfferScope::class,
            'state' => PromotionState::class,
            'review_status' => OfferReview::class,
            'percent_bps' => 'integer',
            'amount_minor' => 'integer',
            'max_discount_minor' => 'integer',
            'buy_quantity' => 'integer',
            'get_quantity' => 'integer',
            'min_subtotal_minor' => 'integer',
            'target_ids' => 'array',
            'schedule' => 'array',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'max_uses_total' => 'integer',
            'max_uses_per_customer' => 'integer',
            'uses_count' => 'integer',
        ];
    }

    /** @return BelongsTo<Restaurant, $this> */
    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class)->withTrashed();
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withTrashed();
    }

    /** @return HasMany<OfferRedemption, $this> */
    public function redemptions(): HasMany
    {
        return $this->hasMany(OfferRedemption::class);
    }
}
