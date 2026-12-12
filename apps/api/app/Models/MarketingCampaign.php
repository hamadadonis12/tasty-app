<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A marketing campaign: a message to many customers, sent now, later, on a
 * schedule or when something happens. Owned by the Notifications module.
 */
final class MarketingCampaign extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        self::creating(fn (self $m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'channel_push' => 'boolean',
            'channel_inbox' => 'boolean',
            'channel_sms' => 'boolean',
            'respect_quiet_hours' => 'boolean',
            'quiet_start' => 'integer',
            'quiet_end' => 'integer',
            'frequency_cap' => 'integer',
            'trigger_delay' => 'integer',
            'send_at' => 'datetime',
            'recurrence_ends_at' => 'datetime',
            'next_run_at' => 'datetime',
            'launched_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<MarketingSegment, $this> */
    public function segment(): BelongsTo
    {
        return $this->belongsTo(MarketingSegment::class, 'segment_id');
    }

    /** @return HasMany<MarketingVariant, $this> */
    public function variants(): HasMany
    {
        return $this->hasMany(MarketingVariant::class, 'campaign_id')->orderBy('code');
    }

    /** @return HasMany<MarketingRun, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(MarketingRun::class, 'campaign_id');
    }
}
