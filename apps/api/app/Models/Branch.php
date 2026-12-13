<?php

declare(strict_types=1);

namespace App\Models;

use App\Application\Cities\CityDirectory;
use App\Application\Menus\BranchMenus;
use App\Domain\Providers\H3Index;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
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

        // A new branch sells the restaurant's first menu until the owner
        // gives it others (restaurant ops, item 4).
        static::created(function (self $branch): void {
            app(BranchMenus::class)->giveDefaultMenu($branch);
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
            'busy_started_at' => 'datetime',
            'auto_accept' => 'boolean',
            'auto_accept_channels' => 'array',
            'auto_accept_preparation_minutes' => 'integer',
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

    /**
     * The number a driver calls the branch on (staging report D6): the
     * branch's own contact number, or the number it shows customers when it
     * has no separate one. The driver app's "Call" and its order details
     * both use this, so they always dial the same number.
     */
    public function phoneForDrivers(): ?string
    {
        foreach (['contact_phone', 'public_phone'] as $field) {
            $phone = trim((string) $this->getAttribute($field));
            if ($phone !== '') {
                return $phone;
            }
        }

        return null;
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

    /** @return HasMany<BranchSpecialDay, $this> */
    public function specialDays(): HasMany
    {
        return $this->hasMany(BranchSpecialDay::class);
    }

    /**
     * The menus this branch sells (restaurant ops, item 4).
     *
     * @return BelongsToMany<Menu, $this>
     */
    public function menus(): BelongsToMany
    {
        return $this->belongsToMany(Menu::class, 'branch_menus')->withPivot('position')->withTimestamps()
            ->orderByPivot('position')->orderBy('menus.position')->orderBy('menus.id');
    }

    /**
     * Whether new orders are accepted without anyone pressing Accept, as
     * TastyLife set it or, when TastyLife did not, as the owner did
     * (restaurant ops, item 3).
     */
    public function autoAcceptsOrders(): bool
    {
        return match ($this->getAttribute('auto_accept_override')) {
            'on' => true,
            'off' => false,
            default => (bool) $this->getAttribute('auto_accept'),
        };
    }

    /** @return list<string> delivery and/or pickup */
    public function autoAcceptChannels(): array
    {
        $channels = $this->getAttribute('auto_accept_channels');

        return array_values(array_intersect(['delivery', 'pickup'], is_array($channels) ? $channels : ['delivery', 'pickup']));
    }
}
