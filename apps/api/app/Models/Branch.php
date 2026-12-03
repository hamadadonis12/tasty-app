<?php

declare(strict_types=1);

namespace App\Models;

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

    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class)->withTrashed();
    }

    public function deliveryZone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class);
    }

    public function hours(): HasMany
    {
        return $this->hasMany(BranchHour::class);
    }

    public function closures(): HasMany
    {
        return $this->hasMany(BranchClosure::class);
    }
}
