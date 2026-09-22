<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One dispatch run. Paired with its rejections, this is what lets an admin
 * answer "why did nobody get this order" with a reason rather than a guess.
 */
class DispatchAttempt extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'ring_reached' => 'integer',
            'candidates_found' => 'integer',
            'occurred_at' => 'datetime',
        ];
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    public function rejections(): HasMany
    {
        return $this->hasMany(DispatchAttemptRejection::class);
    }
}
