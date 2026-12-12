<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * What happened to one campaign message for one customer. Its public_id is
 * the push notification's id. Owned by the Notifications module.
 */
final class MarketingMessage extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected static function booted(): void
    {
        self::creating(fn (self $m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'is_test' => 'boolean',
            'phones' => 'integer',
            'deliver_after' => 'datetime',
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'opened_at' => 'datetime',
            'sms_sent_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<MarketingCampaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(MarketingCampaign::class, 'campaign_id');
    }

    /** @return BelongsTo<MarketingVariant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(MarketingVariant::class, 'variant_id');
    }
}
