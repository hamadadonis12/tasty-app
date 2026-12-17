<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A courier company whose own drivers deliver TastyLife orders
 * (docs/fleet/README.md). It works in one city; its people run it in the
 * fleet portal.
 */
class FleetPartner extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->setAttribute('public_id', $m->getAttribute('public_id') ?? (string) Str::uuid()));
    }

    protected function casts(): array
    {
        return [
            'suspended_at' => 'datetime',
            'require_shift' => 'boolean',
        ];
    }

    public function isActive(): bool
    {
        return $this->getAttribute('status') === 'active';
    }

    /** @return BelongsTo<City, $this> */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /** @return HasMany<FleetMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(FleetMember::class);
    }

    /** @return HasMany<Driver, $this> */
    public function drivers(): HasMany
    {
        return $this->hasMany(Driver::class);
    }

    /** @return HasMany<FleetShiftTarget, $this> */
    public function shiftTargets(): HasMany
    {
        return $this->hasMany(FleetShiftTarget::class);
    }
}
