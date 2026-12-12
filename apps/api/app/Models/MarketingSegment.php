<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A saved set of rules that picks customers for marketing campaigns.
 * Owned by the Notifications module.
 *
 * @property array<string, mixed> $rules
 */
final class MarketingSegment extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        self::creating(fn (self $m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return ['rules' => 'array', 'archived_at' => 'datetime'];
    }
}
