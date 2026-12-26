<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One in-app call between an order's customer and its driver
 * (docs/ops/in-app-calls.md).
 *
 * Who called whom, when it rang, was answered and ended, and how long it
 * lasted. Never any sound, never a phone number.
 *
 * @property string $public_id
 * @property Carbon $ringing_until
 * @property Carbon|null $answered_at
 * @property Carbon|null $ended_at
 */
final class CallSession extends Model
{
    use HasFactory;

    public const RINGING = 'ringing';

    public const ACTIVE = 'active';

    public const ENDED = 'ended';

    public const DECLINED = 'declined';

    public const MISSED = 'missed';

    public const CANCELLED = 'cancelled';

    public const FAILED = 'failed';

    /** The statuses of a call still going on. */
    public const LIVE = [self::RINGING, self::ACTIVE];

    protected $guarded = [];

    protected static function booted(): void
    {
        self::creating(fn (self $c) => $c->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'ringing_until' => 'datetime',
            'answered_at' => 'datetime',
            'ended_at' => 'datetime',
            'duration_seconds' => 'integer',
            'caller_user_id' => 'integer',
            'callee_user_id' => 'integer',
            'driver_id' => 'integer',
            'branch_id' => 'integer',
            'order_id' => 'integer',
        ];
    }

    /** @return BelongsTo<Delivery, $this> */
    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    /** @return HasMany<CallSignal, $this> */
    public function signals(): HasMany
    {
        return $this->hasMany(CallSignal::class);
    }

    public function status(): string
    {
        return (string) $this->getAttribute('status');
    }

    public function isLive(): bool
    {
        return in_array($this->status(), self::LIVE, true);
    }

    public function callerRole(): string
    {
        return (string) $this->getAttribute('caller_role');
    }

    /**
     * The side being called. Calls from before the restaurant could call
     * have no callee_role: then it is the customer-driver pair.
     */
    public function calleeRole(): string
    {
        return (string) ($this->getAttribute('callee_role') ?? self::otherRole($this->callerRole()));
    }

    /** The other side of this call from $role. */
    public function otherSide(string $role): string
    {
        return $role === $this->callerRole() ? $this->calleeRole() : $this->callerRole();
    }

    /** The other side of a customer-driver call (calls without a restaurant). */
    public static function otherRole(string $role): string
    {
        return $role === 'customer' ? 'driver' : 'customer';
    }

    /**
     * 'customer', 'driver' or 'restaurant' for this account, or null when it is
     * neither party. A call ringing at a branch has no callee yet: whoever
     * answers there is checked by DeliveryCalls::find (branch access).
     */
    public function roleOf(int $userId): ?string
    {
        $caller = (int) $this->getAttribute('caller_user_id');
        $callee = (int) $this->getAttribute('callee_user_id');

        return match ($userId) {
            $caller => $this->callerRole(),
            $callee => $this->calleeRole(),
            default => null,
        };
    }

    /** Ringing at a branch, nobody there has answered yet. */
    public function ringsAtBranch(): bool
    {
        return $this->calleeRole() === 'restaurant' && $this->getAttribute('callee_user_id') === null;
    }
}
