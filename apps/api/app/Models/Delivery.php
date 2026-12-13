<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Deliveries\DeliveryStage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class Delivery extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $d) => $d->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'stage' => DeliveryStage::class,
            'payout_centimes' => 'integer',
            'busy_bonus_centimes' => 'integer',
            'driver_slot' => 'integer',
            'pickup_grid_distance' => 'integer',
            'dropoff_grid_distance' => 'integer',
            'pickup_eta_at' => 'datetime',
            'dropoff_eta_at' => 'datetime',
            'assigned_at' => 'datetime',
            'help_requested_at' => 'datetime',
            'picked_up_at' => 'datetime',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'proof_photo_taken_at' => 'datetime',
            'proof_photo_removed_at' => 'datetime',
            'left_at_door' => 'boolean',
            'driver_nearby_at' => 'datetime',
            'escalated_at' => 'datetime',
            'completed_by_operations' => 'boolean',
        ];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<Driver, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    /** @return HasMany<DeliveryEvent, $this> */
    public function events(): HasMany
    {
        // occurred_at is kept to the second: the id keeps two events of the
        // same second in the order they were written.
        return $this->hasMany(DeliveryEvent::class)->orderBy('occurred_at')->orderBy('id');
    }

    /** @return HasMany<DispatchOffer, $this> */
    public function offers(): HasMany
    {
        return $this->hasMany(DispatchOffer::class);
    }

    /** @return HasMany<DispatchAttempt, $this> */
    public function attempts(): HasMany
    {
        return $this->hasMany(DispatchAttempt::class);
    }

    /** @return HasOne<HandoverCode, $this> */
    public function handoverCode(): HasOne
    {
        return $this->hasOne(HandoverCode::class);
    }

    /** @return HasMany<HandoverAttempt, $this> */
    public function handoverAttempts(): HasMany
    {
        return $this->hasMany(HandoverAttempt::class);
    }

    /**
     * What the trip paid.
     *
     * @return HasOne<DriverEarning, $this>
     */
    public function earning(): HasOne
    {
        return $this->hasOne(DriverEarning::class)->where('kind', DriverEarning::DELIVERY);
    }

    /**
     * The customer's tip, once it is the driver's (tracker #54).
     *
     * @return HasOne<DriverEarning, $this>
     */
    public function tipEarning(): HasOne
    {
        return $this->hasOne(DriverEarning::class)->where('kind', DriverEarning::TIP);
    }

    public function isActive(): bool
    {
        return $this->stage->isActive();
    }

    /** The order's reference, for lists that show deliveries side by side (G-124). */
    public function orderReference(): ?string
    {
        $order = $this->getRelationValue('order');

        return $order instanceof Order ? (string) $order->getAttribute('reference') : null;
    }

    /** The branch the food is collected from. */
    public function pickupBranch(): ?Branch
    {
        $order = $this->getRelationValue('order');
        $branch = $order instanceof Order ? $order->getRelationValue('branch') : null;

        return $branch instanceof Branch ? $branch : null;
    }

    /** The drop-off area (not the address) of the order. */
    public function dropoffArea(): ?string
    {
        $order = $this->getRelationValue('order');

        return $order instanceof Order ? $order->dropoffArea() : null;
    }

    public function stageValue(): DeliveryStage
    {
        $stage = $this->getAttribute('stage');

        return $stage instanceof DeliveryStage ? $stage : DeliveryStage::from((string) $stage);
    }

    /**
     * The delivery this one was added to, when carried as a group (G-124).
     *
     * @return BelongsTo<self, $this>
     */
    public function groupedWith(): BelongsTo
    {
        return $this->belongsTo(self::class, 'grouped_with_delivery_id');
    }

    /** The stages before the food is collected, when another order may still join (G-124). */
    public const BEFORE_PICKUP = ['assigned', 'toRestaurant', 'atRestaurant'];

    /**
     * Which of a driver's deliveries to act on first: anything still to be
     * collected, then in the order they were taken (tracker G-124). A driver
     * carrying two orders collects both before leaving the restaurant.
     */
    public const FOCUS_ORDER = "case when stage in ('assigned', 'toRestaurant', 'atRestaurant') then 0 else 1 end, assigned_at, id";

    /** How long a live delivery may sit unmoved before it is "stuck". */
    public const STUCK_AFTER_MINUTES = 15;

    /**
     * Live deliveries that have not moved for a while: the one definition of
     * "stuck", used by the dashboard count and the deliveries filter alike.
     * They used to define it separately and could drift apart (audit G-176).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeStuck(Builder $query): Builder
    {
        return $query
            ->whereNotIn('stage', [DeliveryStage::Delivered->value, DeliveryStage::Cancelled->value, DeliveryStage::Reassigned->value])
            ->where('updated_at', '<', now()->subMinutes(self::STUCK_AFTER_MINUTES));
    }
}
