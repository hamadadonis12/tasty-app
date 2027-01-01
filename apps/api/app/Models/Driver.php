<?php

declare(strict_types=1);

namespace App\Models;

use App\Application\Cities\CityDirectory;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Drivers\KycStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class Driver extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(function (self $d): void {
            $d->public_id ??= (string) Str::uuid();
            // A driver works in one city (audit G-117).
            $d->city_id ??= app(CityDirectory::class)->defaultId();
        });
    }

    protected function casts(): array
    {
        return [
            'kyc_status' => KycStatus::class,
            'last_online_at' => 'datetime',
            'kyc_decided_at' => 'datetime',
            'idle_since' => 'datetime',
            'fleet_paused_at' => 'datetime',
            'rating_count' => 'integer',
            'rating_total' => 'integer',
        ];
    }

    /** @return BelongsTo<City, $this> */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<DriverVehicle, $this> */
    public function vehicles(): HasMany
    {
        return $this->hasMany(DriverVehicle::class);
    }

    /** @return HasOne<DriverVehicle, $this> */
    public function activeVehicle(): HasOne
    {
        return $this->hasOne(DriverVehicle::class)->where('active', true);
    }

    /** @return HasMany<DriverDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(DriverDocument::class);
    }

    /** @return HasMany<DriverKycEvent, $this> */
    public function kycEvents(): HasMany
    {
        return $this->hasMany(DriverKycEvent::class)->orderBy('occurred_at')->orderBy('id');
    }

    /** @return HasMany<DriverLocation, $this> */
    public function locations(): HasMany
    {
        return $this->hasMany(DriverLocation::class);
    }

    /** @return BelongsTo<DriverLocation, $this> */
    public function currentLocation(): BelongsTo
    {
        return $this->belongsTo(DriverLocation::class, 'current_location_id');
    }

    /** @return HasMany<Delivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }

    /** @return HasMany<DriverEarning, $this> */
    public function earnings(): HasMany
    {
        return $this->hasMany(DriverEarning::class);
    }

    public function isOnline(): bool
    {
        return $this->availability === 'online';
    }

    public function isTastyManaged(): bool
    {
        return $this->managed_by === 'tastylife';
    }

    /** @return BelongsTo<FleetPartner, $this> */
    public function fleetPartner(): BelongsTo
    {
        return $this->belongsTo(FleetPartner::class);
    }

    /**
     * The drivers a logistics portal company runs: a delivery company's own,
     * or for TastyLife Logistics every TastyLife driver of its city.
     *
     * @param  Builder<self>  $query
     */
    public function scopeInFleet(Builder $query, FleetPartner|int $fleet): void
    {
        $fleet = $fleet instanceof FleetPartner ? $fleet : FleetPartner::query()->find($fleet);

        if ($fleet === null) {
            $query->whereRaw('false');

            return;
        }

        if ($fleet->isTastyLife()) {
            $query->whereNull($query->qualifyColumn('fleet_partner_id'))
                ->where($query->qualifyColumn('managed_by'), 'tastylife')
                ->where($query->qualifyColumn('city_id'), $fleet->getAttribute('city_id'));

            return;
        }

        $query->where($query->qualifyColumn('fleet_partner_id'), $fleet->id);
    }

    /**
     * The company that runs this driver in the logistics portal: their
     * delivery company, or TastyLife Logistics for a TastyLife driver.
     */
    public function company(): ?FleetPartner
    {
        if ($this->getAttribute('fleet_partner_id') !== null) {
            return $this->fleetPartner;
        }

        return $this->isTastyManaged() ? FleetPartner::tastyLifeIn((int) $this->getAttribute('city_id')) : null;
    }

    /**
     * Whether TastyLife may send this driver its orders (docs/fleet/README.md):
     * a TastyLife driver, or a fleet partner's driver whose fleet is active
     * and who is not paused by the fleet.
     */
    public function worksForDispatch(): bool
    {
        if ($this->isTastyManaged()) {
            // TastyLife Logistics can pause its own drivers too.
            return $this->getAttribute('fleet_paused_at') === null;
        }

        if ($this->managed_by !== 'fleet' || $this->getAttribute('fleet_paused_at') !== null) {
            return false;
        }

        return $this->fleetPartner?->isActive() === true;
    }

    /**
     * Whether the last fix is recent enough to dispatch on.
     *
     * A driver in a tunnel, or one who force-quit the app, still has a
     * location - it is just no longer true. Dispatching on a stale fix strands
     * an order at a restaurant.
     */
    public function hasFreshLocation(?int $ttlSeconds = null): bool
    {
        $ttlSeconds ??= (int) config('dispatch.location_ttl_seconds');
        $location = $this->currentLocation;

        return $location !== null
            && $location->recorded_at->gt(now()->subSeconds($ttlSeconds));
    }

    public function activeDelivery(): ?Delivery
    {
        // Loaded with a list (audit G-159), so a page of drivers is one query
        // for their deliveries rather than one per driver.
        if ($this->relationLoaded('currentDelivery')) {
            return $this->getRelation('currentDelivery');
        }

        return $this->currentDelivery()->first();
    }

    /**
     * The delivery to act on now. With two grouped deliveries (G-124), the
     * one still to be collected, then the one taken first.
     *
     * @return HasOne<Delivery, $this>
     */
    public function currentDelivery(): HasOne
    {
        return $this->hasOne(Delivery::class)
            ->whereNotIn('stage', [
                DeliveryStage::Delivered->value,
                DeliveryStage::Cancelled->value,
                DeliveryStage::Reassigned->value,
            ])
            ->orderByRaw(Delivery::FOCUS_ORDER);
    }

    /**
     * Every delivery the driver holds: one, or two carried together (G-124),
     * in the order to act on them.
     *
     * @return HasMany<Delivery, $this>
     */
    public function liveDeliveries(): HasMany
    {
        return $this->hasMany(Delivery::class)
            ->whereNotIn('stage', [
                DeliveryStage::Delivered->value,
                DeliveryStage::Cancelled->value,
                DeliveryStage::Reassigned->value,
            ])
            ->orderByRaw(Delivery::FOCUS_ORDER);
    }

    public function hasActiveDelivery(): bool
    {
        return $this->activeDelivery() !== null;
    }

    /**
     * How long this driver has been waiting, as at a given instant.
     *
     * The instant is a parameter rather than now() for a reason that took a
     * failing test to surface: ranking measures every candidate's idle time,
     * and if each measurement reads the clock separately, two drivers with the
     * *same* idle_since come out different by microseconds. The fairness
     * tie-break then turns on evaluation order instead of on anything real.
     * One reference instant per ranking run makes equal drivers actually equal.
     */
    public function idleMinutesAt(\DateTimeInterface $at): float
    {
        return $this->idle_since === null
            ? 0.0
            : (float) $this->idle_since->diffInMinutes($at);
    }

    public function idleMinutes(): float
    {
        return $this->idleMinutesAt(now());
    }
}
