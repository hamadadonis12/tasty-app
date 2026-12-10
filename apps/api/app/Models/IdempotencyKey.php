<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IdempotencyKey extends Model
{
    use HasFactory;
    use MassPrunable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['response_body' => 'array', 'completed_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Two days.
     *
     * A retry arrives within seconds or minutes. Past two days the key
     * protects nothing, and orders carry their own uniqueness on
     * (customer, key) in any case.
     */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(2));
    }
}
