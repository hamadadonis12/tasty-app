<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * When deliveries cost more, in one city or everywhere (tracker G-124, #59).
 *
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property ?int $city_id
 * @property ?array<int, int> $days
 * @property ?string $starts_at
 * @property ?string $ends_at
 * @property ?int $demand_ratio_basis_points
 * @property int $demand_min_waiting
 * @property string $surcharge_type
 * @property int $surcharge_value
 * @property ?int $max_surcharge_centimes
 * @property string $currency
 * @property int $driver_share_basis_points
 * @property bool $active
 */
class BusyFeeRule extends Model
{
    use HasFactory;

    public const FIXED = 'fixed';

    public const PERCENT = 'percent';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $rule) => $rule->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'days' => 'array',
            'demand_ratio_basis_points' => 'integer',
            'demand_min_waiting' => 'integer',
            'surcharge_value' => 'integer',
            'max_surcharge_centimes' => 'integer',
            'driver_share_basis_points' => 'integer',
            'active' => 'boolean',
        ];
    }

    /** @return BelongsTo<City, $this> */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }
}
