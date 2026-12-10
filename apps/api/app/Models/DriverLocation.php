<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DriverLocation extends Model
{
    use HasFactory;
    use MassPrunable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['lat' => 'float', 'lng' => 'float', 'recorded_at' => 'datetime'];
    }

    /** @return BelongsTo<Driver, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    public function isFresh(?int $ttlSeconds = null): bool
    {
        $ttlSeconds ??= (int) config('dispatch.location_ttl_seconds');

        return $this->recorded_at->gt(now()->subSeconds($ttlSeconds));
    }

    /**
     * Thirty days of position history.
     *
     * Enough to investigate a disputed delivery; beyond that it is a record
     * of where a person was, kept for no operational reason. Each driver's
     * current position is never pruned, however old: it is what the admin
     * console shows as "last seen", and drivers.current_location_id would
     * otherwise be quietly nulled for anyone off shift for a month.
     */
    public function prunable(): Builder
    {
        return static::where('recorded_at', '<', now()->subDays(30))
            ->whereNotIn('id', Driver::query()->whereNotNull('current_location_id')->select('current_location_id'));
    }
}
