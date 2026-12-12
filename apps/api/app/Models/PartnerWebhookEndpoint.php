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
 * Where a partner wants events sent, and which (tracker G-126).
 *
 * @property int $id
 * @property string $public_id
 * @property int $partner_app_id
 * @property string $url
 * @property list<string> $event_types
 * @property string $secret
 * @property bool $active
 * @property int $consecutive_failures
 * @property ?Carbon $disabled_at
 * @property ?string $disabled_reason
 * @property ?Carbon $last_success_at
 * @property ?Carbon $last_failure_at
 * @property ?int $pos_connection_id the endpoint of a POS connection
 */
class PartnerWebhookEndpoint extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['secret'];

    protected static function booted(): void
    {
        static::creating(fn (self $endpoint) => $endpoint->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'event_types' => 'array',
            // Needed in clear to sign each delivery, so encrypted, not hashed.
            'secret' => 'encrypted',
            'active' => 'boolean',
            'consecutive_failures' => 'integer',
            'disabled_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<PartnerApp, $this> */
    public function app(): BelongsTo
    {
        return $this->belongsTo(PartnerApp::class, 'partner_app_id');
    }

    /** @return HasMany<PartnerWebhookDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(PartnerWebhookDelivery::class);
    }
}
