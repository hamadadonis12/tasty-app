<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * How a delivery is priced in one zone, or everywhere (audit G-115).
 *
 * @property int $id
 * @property string $public_id
 * @property ?int $delivery_zone_id
 * @property string $name
 * @property int $base_fee_centimes
 * @property int $per_ring_centimes
 * @property ?int $max_fee_centimes
 * @property ?array<int, array{up_to_rings: int, fee_centimes: int}> $distance_bands
 * @property ?int $minimum_order_centimes
 * @property ?int $small_order_threshold_centimes
 * @property ?int $small_order_fee_centimes
 * @property string $currency
 * @property bool $active
 */
class DeliveryFeeRule extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $rule) => $rule->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'base_fee_centimes' => 'integer',
            'per_ring_centimes' => 'integer',
            'max_fee_centimes' => 'integer',
            'distance_bands' => 'array',
            'minimum_order_centimes' => 'integer',
            'small_order_threshold_centimes' => 'integer',
            'small_order_fee_centimes' => 'integer',
            'active' => 'boolean',
        ];
    }

    /** @return BelongsTo<DeliveryZone, $this> */
    public function deliveryZone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class);
    }
}
