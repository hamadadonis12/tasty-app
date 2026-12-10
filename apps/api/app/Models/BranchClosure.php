<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A temporary closure that overrides the weekly schedule.
 *
 * A null ends_at means "closed until someone reopens it" - the power is out,
 * the kitchen has flooded - and blocks every future opening until it is ended.
 *
 * @property Carbon $starts_at
 * @property Carbon|null $ends_at
 */
class BranchClosure extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $c) => $c->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withTrashed();
    }

    public function coversIndefinitely(): bool
    {
        return $this->ends_at === null;
    }
}
