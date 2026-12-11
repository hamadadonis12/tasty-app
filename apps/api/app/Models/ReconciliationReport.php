<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * The daily comparison of orders, payments recorded and settlements (audit G-123).
 */
class ReconciliationReport extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->setAttribute('public_id', $m->getAttribute('public_id') ?? (string) Str::uuid()));
    }

    protected function casts(): array
    {
        return [
            'business_date' => 'date',
            'totals' => 'array',
            'orders_checked' => 'integer',
            'mismatch_count' => 'integer',
            'generated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<City, $this> */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /** @return HasMany<ReconciliationMismatch, $this> */
    public function mismatches(): HasMany
    {
        return $this->hasMany(ReconciliationMismatch::class);
    }
}
