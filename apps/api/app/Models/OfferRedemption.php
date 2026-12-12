<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\OfferRedemptionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One order's use of an offer; released when the order is cancelled.
 */
class OfferRedemption extends Model
{
    /** @use HasFactory<OfferRedemptionFactory> */
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer'];
    }

    /** @return BelongsTo<Offer, $this> */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }
}
