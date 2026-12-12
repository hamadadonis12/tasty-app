<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A restaurant accepting one version of its contract (close-out A5): who
 * clicked, when, and from which address.
 */
class RestaurantContractAcceptance extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'accepted_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<RestaurantContract, $this> */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(RestaurantContract::class, 'restaurant_contract_id');
    }
}
