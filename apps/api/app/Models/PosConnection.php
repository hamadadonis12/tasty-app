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
 * A branch connected to a POS (docs/integrations/pos-api.md). Its public id
 * is the location id the POS sends with every call.
 *
 * @property int $id
 * @property string $public_id
 * @property int $partner_app_id
 * @property int $restaurant_id
 * @property int $branch_id
 * @property string $environment production | sandbox
 * @property string $status pending | active | disabled
 * @property bool $auto_accept
 * @property ?string $external_location_id
 * @property ?int $partner_webhook_endpoint_id
 * @property ?string $last_store_status
 * @property ?Carbon $last_store_status_at
 * @property ?Carbon $enabled_at
 * @property ?Carbon $disabled_at
 * @property ?string $disabled_reason
 * @property ?Carbon $removed_at
 */
class PosConnection extends Model
{
    use HasFactory;

    public const PENDING = 'pending';

    public const ACTIVE = 'active';

    public const DISABLED = 'disabled';

    public const PRODUCTION = 'production';

    public const SANDBOX = 'sandbox';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $connection) => $connection->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'auto_accept' => 'boolean',
            'last_store_status_at' => 'datetime',
            'enabled_at' => 'datetime',
            'disabled_at' => 'datetime',
            'removed_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE && $this->removed_at === null;
    }

    public function isSandbox(): bool
    {
        return $this->environment === self::SANDBOX;
    }

    /** @return BelongsTo<PartnerApp, $this> */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(PartnerApp::class, 'partner_app_id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<PartnerWebhookEndpoint, $this> */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(PartnerWebhookEndpoint::class, 'partner_webhook_endpoint_id');
    }

    /** @return HasMany<PosOrder, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(PosOrder::class);
    }

    /** @return HasMany<PosMenuImport, $this> */
    public function menuImports(): HasMany
    {
        return $this->hasMany(PosMenuImport::class);
    }
}
