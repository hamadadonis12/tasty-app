<?php

declare(strict_types=1);

namespace App\Models;

use App\Application\Cities\CityDirectory;
use App\Domain\Providers\H3Index;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Branch extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::saving(function (self $branch): void {
            $branch->public_id ??= (string) Str::uuid();

            // A branch sells in its restaurant's currency and sits in its
            // restaurant's city unless placed elsewhere (audit G-117, G-40).
            if (! $branch->exists) {
                $restaurant = Restaurant::withTrashed()->find($branch->getAttribute('restaurant_id'));
                $branch->city_id ??= $restaurant?->getAttribute('city_id') ?? app(CityDirectory::class)->defaultId();
                if (! $branch->isDirty('currency') && $restaurant !== null) {
                    $branch->currency = (string) ($restaurant->getAttribute('currency') ?? 'CDF');
                }
                // And keeps its city's clock unless told otherwise; the
                // column's own default is Kinshasa's.
                if ($branch->getAttribute('timezone') === null) {
                    $branch->setAttribute('timezone', app(CityDirectory::class)->timezone((int) $branch->city_id));
                }
            }

            /*
             * The cell is derived here, from the coordinates, on every write.
             *
             * It is never accepted from a client: a branch able to declare its
             * own H3 cell could place itself next to every driver in the city
             * and take the whole queue.
             */
            if ($branch->isDirty(['lat', 'lng']) || $branch->h3_cell === null) {
                $branch->h3_cell = app(H3Index::class)->latLngToCell(
                    (float) $branch->lat,
                    (float) $branch->lng,
                    (int) config('dispatch.h3.resolution'),
                );
            }
        });
    }

    protected function casts(): array
    {
        return [
            'lat' => 'float',
            'lng' => 'float',
            'preparation_minutes' => 'integer',
            'busy_extra_minutes' => 'integer',
            'busy_until' => 'datetime',
            // The branch's own cover, when it has one (RestaurantImages).
            'cover_variants' => 'array',
        ];
    }

    /** The kitchen said it is busy, and that has not run out (audit G-131). */
    public function isBusy(): bool
    {
        $until = $this->getAttribute('busy_until');

        return $until !== null && $until->gt(now()) && (int) $this->getAttribute('busy_extra_minutes') > 0;
    }

    /** Preparation time as customers and dispatch should plan with it now. */
    public function effectivePreparationMinutes(): int
    {
        return (int) $this->preparation_minutes + ($this->isBusy() ? (int) $this->getAttribute('busy_extra_minutes') : 0);
    }

    /** @return BelongsTo<Restaurant, $this> */
    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class)->withTrashed();
    }

    /** @return BelongsTo<City, $this> */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /** @return BelongsTo<District, $this> */
    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    /** @return BelongsTo<DeliveryZone, $this> */
    public function deliveryZone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class);
    }

    /** @return HasMany<BranchHour, $this> */
    public function hours(): HasMany
    {
        return $this->hasMany(BranchHour::class);
    }

    /** @return HasMany<BranchClosure, $this> */
    public function closures(): HasMany
    {
        return $this->hasMany(BranchClosure::class);
    }
}
