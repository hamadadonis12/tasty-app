<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\FleetDriverInviteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A driver a fleet added before they had the app: when someone signs up in
 * the driver app with this phone number, they join the fleet at once.
 *
 * @property Carbon|null $joined_at
 * @property Carbon|null $cancelled_at
 */
class FleetDriverInvite extends Model
{
    /** @use HasFactory<FleetDriverInviteFactory> */
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->setAttribute('public_id', $m->getAttribute('public_id') ?? (string) Str::uuid()));
    }

    protected function casts(): array
    {
        return [
            'joined_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'sms_sent_at' => 'datetime',
        ];
    }

    public function isOpen(): bool
    {
        return $this->joined_at === null && $this->cancelled_at === null;
    }

    /** @return BelongsTo<FleetPartner, $this> */
    public function fleet(): BelongsTo
    {
        return $this->belongsTo(FleetPartner::class, 'fleet_partner_id');
    }

    /** @return BelongsTo<Driver, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }
}
