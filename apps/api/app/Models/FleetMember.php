<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person who runs a fleet in the fleet portal: its owner (everything,
 * money and team included) or a dispatcher (drivers, map and shifts).
 */
class FleetMember extends Model
{
    use HasFactory;

    public const OWNER = 'owner';

    public const DISPATCHER = 'dispatcher';

    protected $guarded = [];

    public function isOwner(): bool
    {
        return $this->getAttribute('role') === self::OWNER;
    }

    /** @return BelongsTo<FleetPartner, $this> */
    public function fleet(): BelongsTo
    {
        return $this->belongsTo(FleetPartner::class, 'fleet_partner_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
