<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Deliveries\DeliveryStage;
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

    public function earning(): HasOne
    {
        return $this->hasOne(DriverEarning::class);
    }

    public function isActive(): bool
    {
        return $this->stage->isActive();
    }
}
