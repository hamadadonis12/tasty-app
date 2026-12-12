<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A partner's API key (tracker G-126). Only its hash and a public prefix are
 * kept; the key itself is shown once.
 *
 * @property int $id
 * @property string $public_id
 * @property int $partner_app_id
 * @property string $name
 * @property string $prefix
 * @property string $key_hash
 * @property string $last_four
 * @property ?Carbon $last_used_at
 * @property ?Carbon $expires_at
 * @property ?Carbon $revoked_at
 * @property ?int $pos_connection_id a key for one POS location only
 */
class PartnerApiKey extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['key_hash'];

    protected static function booted(): void
    {
        static::creating(fn (self $key) => $key->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<PartnerApp, $this> */
    public function app(): BelongsTo
    {
        return $this->belongsTo(PartnerApp::class, 'partner_app_id');
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
