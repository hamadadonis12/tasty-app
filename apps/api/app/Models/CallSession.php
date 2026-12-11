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

    /** The other side of the call from $role. */
    public static function otherRole(string $role): string
    {
        return $role === 'customer' ? 'driver' : 'customer';
    }

    /** 'customer' or 'driver' for this account, or null when it is neither party. */
    public function roleOf(int $userId): ?string
    {
        $caller = (int) $this->getAttribute('caller_user_id');
        $callee = (int) $this->getAttribute('callee_user_id');

        return match ($userId) {
            $caller => $this->callerRole(),
            $callee => self::otherRole($this->callerRole()),
            default => null,
        };
    }
}
