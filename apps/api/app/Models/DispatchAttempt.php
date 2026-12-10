<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Deliveries\DeliveryStage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One dispatch run. Paired with its rejections, this is what lets an admin
 * answer "why did nobody get this order" with a reason rather than a guess.
 */
class DispatchAttempt extends Model
{
    use HasFactory;
    use MassPrunable;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'ring_reached' => 'integer',
            'candidates_found' => 'integer',
            'occurred_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Delivery, $this> */
    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    /** @return HasMany<DispatchAttemptRejection, $this> */
    public function rejections(): HasMany
    {
        return $this->hasMany(DispatchAttemptRejection::class);
    }

    /**
     * Dispatch runs for finished deliveries, after the retention period
     * (audit NF-058). Their rejections go with them (cascade).
     */
    public function prunable(): Builder
    {
        return static::query()
            ->where('occurred_at', '<', now()->subDays((int) config('retention.dispatch_attempts_days')))
            ->whereHas('delivery', fn (Builder $d) => $d->whereIn('stage', DeliveryStage::terminalValues()));
    }
}
