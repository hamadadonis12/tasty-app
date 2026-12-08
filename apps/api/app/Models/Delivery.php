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
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(DeliveryEvent::class)->orderBy('occurred_at');
    }

    public function offers(): HasMany
    {
        return $this->hasMany(DispatchOffer::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(DispatchAttempt::class);
    }

    public function handoverCode(): HasOne
    {
        return $this->hasOne(HandoverCode::class);
    }

    public function handoverAttempts(): HasMany
    {
        return $this->hasMany(HandoverAttempt::class);
    }

    /** What the trip paid. */
    public function earning(): HasOne
    {
        return $this->hasOne(DriverEarning::class)->where('kind', DriverEarning::DELIVERY);
    }

    /** The customer's tip, once it is the driver's (tracker #54). */
    public function tipEarning(): HasOne
    {
        return $this->hasOne(DriverEarning::class)->where('kind', DriverEarning::TIP);
    }

    public function isActive(): bool
    {
        return $this->stage->isActive();
    }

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
