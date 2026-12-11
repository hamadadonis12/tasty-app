<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Deliveries\DeliveryStage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A verification attempt. Records the outcome and never the value submitted -
 * storing the digits someone typed would recreate the leak the hashing
 * removes, and a near-miss is still most of the secret.
 */
class HandoverAttempt extends Model
{
    use HasFactory;
    use MassPrunable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['attempted_at' => 'datetime'];
    }

    /** @return BelongsTo<Delivery, $this> */
    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    /**
     * Code attempts for finished deliveries, after the retention period
     * (audits NF-058, NF-051): they carry the driver's IP address.
     */
    public function prunable(): Builder
    {
        return static::query()
            ->where('attempted_at', '<', now()->subDays((int) config('retention.handover_attempts_days')))
            ->whereHas('delivery', fn (Builder $d) => $d->whereIn('stage', DeliveryStage::terminalValues()));
    }
}
