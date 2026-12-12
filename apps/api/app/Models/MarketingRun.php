<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * One sending of a campaign to its audience. Owned by the Notifications module.
 */
final class MarketingRun extends Model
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
            'audience' => 'integer',
            'cursor_user_id' => 'integer',
            'batches_done' => 'integer',
            'generation' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'progress_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<MarketingCampaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(MarketingCampaign::class, 'campaign_id');
    }
}
