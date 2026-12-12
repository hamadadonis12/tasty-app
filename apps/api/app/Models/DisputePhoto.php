<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\DisputePhotoFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A photo the customer sent with a problem report, as it was opened or
 * afterwards (plan S2, package "After ordering"). The file is encrypted on
 * the private documents disk and shown only through short-lived links;
 * `path` is null once it has been deleted after the retention period.
 *
 * @property string $public_id
 * @property string|null $path
 * @property Carbon|null $created_at
 * @property Carbon|null $removed_at
 */
class DisputePhoto extends Model
{
    /** @use HasFactory<DisputePhotoFactory> */
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->setAttribute('public_id', $m->getAttribute('public_id') ?? (string) Str::uuid()));
    }

    protected function casts(): array
    {
        return [
            'width' => 'integer',
            'height' => 'integer',
            'size_bytes' => 'integer',
            'created_at' => 'datetime',
            'removed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Dispute, $this> */
    public function dispute(): BelongsTo
    {
        return $this->belongsTo(Dispute::class);
    }
}
