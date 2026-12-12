<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Promotions\AdPlacement;
use App\Domain\Promotions\AdTargetType;
use Database\Factories\AdBannerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A promoted banner in the customer app (AdBanners).
 *
 * @property string $public_id
 * @property string $title
 * @property AdPlacement $placement
 * @property AdTargetType $target_type
 * @property Carbon $starts_at
 * @property Carbon|null $ends_at
 * @property int $position
 * @property bool $active
 */
class AdBanner extends Model
{
    /** @use HasFactory<AdBannerFactory> */
    use HasFactory;

    protected $guarded = [];

    /** @var array<string, mixed> */
    protected $attributes = ['active' => true, 'position' => 0];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->setAttribute('public_id', $m->getAttribute('public_id') ?? (string) Str::uuid()));
    }

    protected function casts(): array
    {
        return [
            'placement' => AdPlacement::class,
            'target_type' => AdTargetType::class,
            'image_variants' => 'array',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'position' => 'integer',
            'active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Restaurant, $this> */
    public function targetRestaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class, 'target_restaurant_id')->withTrashed();
    }

    /** @return BelongsTo<MenuItem, $this> */
    public function targetItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class, 'target_menu_item_id');
    }

    /** @return BelongsTo<Cuisine, $this> */
    public function targetCuisine(): BelongsTo
    {
        return $this->belongsTo(Cuisine::class, 'target_cuisine_id');
    }

    /** @return BelongsToMany<City, $this> */
    public function cities(): BelongsToMany
    {
        return $this->belongsToMany(City::class, 'ad_banner_cities');
    }

    /** @return BelongsToMany<DeliveryZone, $this> */
    public function zones(): BelongsToMany
    {
        return $this->belongsToMany(DeliveryZone::class, 'ad_banner_zones');
    }

    /** Switched on and inside its dates. */
    public function isRunning(?Carbon $at = null): bool
    {
        $at ??= now();

        return $this->active
            && $this->starts_at->lte($at)
            && ($this->ends_at === null || $this->ends_at->gt($at));
    }
}
