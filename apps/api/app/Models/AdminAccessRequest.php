<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * "Request access" to the admin console from an address that is not allowed
 * (docs/ops/admin-vpn.md).
 *
 * @property int $id
 * @property string $public_id
 * @property int $user_id
 * @property string $ip_address
 * @property ?string $user_agent
 * @property ?string $token_hash
 * @property ?Carbon $token_expires_at
 * @property string $status unconfirmed | waiting | approved | denied | expired
 * @property ?Carbon $confirmed_at
 * @property ?int $decided_by
 * @property ?Carbon $decided_at
 * @property ?string $decision_reason
 * @property ?Carbon $created_at
 * @property-read User $user
 */
class AdminAccessRequest extends Model
{
    use HasFactory;

    public const UNCONFIRMED = 'unconfirmed';

    public const WAITING = 'waiting';

    public const APPROVED = 'approved';

    public const DENIED = 'denied';

    public const EXPIRED = 'expired';

    protected $guarded = [];

    protected $hidden = ['token_hash'];

    protected static function booted(): void
    {
        static::creating(fn (self $request) => $request->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'token_expires_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
