<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Deliveries\DeliveryStage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class DispatchOffer extends Model
{
    use HasFactory;
    use MassPrunable;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $o) => $o->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'offered_at' => 'datetime',
            'responded_at' => 'datetime',
            'rank' => 'integer',
            'score' => 'float',
            'group_extra_minutes' => 'integer',
        ];
    }

    /** @return BelongsTo<Delivery, $this> */
    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    /** @return BelongsTo<Driver, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    /**
     * The driver's delivery this order would be added to (grouped deliveries, G-124).
     *
     * @return BelongsTo<Delivery, $this>
     */
    public function groupedWith(): BelongsTo
    {
        return $this->belongsTo(Delivery::class, 'grouped_with_delivery_id');
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isOpen(): bool
    {
        return $this->status === 'offered' && ! $this->isExpired();
    }

    /**
     * Seconds left, for display only.
     *
     * The app receives expires_at as an absolute instant and renders the
     * remainder from it. Sending a duration instead would let a paused app or
     * a skewed clock quietly extend the offer.
     */
    public function secondsRemaining(): int
    {
        return max(0, (int) now()->diffInSeconds($this->expires_at, false));
    }

    /**
     * Answered, lapsed or withdrawn offers on finished deliveries, after the
     * retention period (audit NF-058). An open offer is never removed.
     */
    public function prunable(): Builder
    {
        return static::query()
            ->where('status', '!=', 'offered')
            ->where('offered_at', '<', now()->subDays((int) config('retention.dispatch_offers_days')))
            ->whereHas('delivery', fn (Builder $d) => $d->whereIn('stage', DeliveryStage::terminalValues()));
    }
}
