<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A photo a customer sent with a problem on an order (package "After
 * ordering"). The file is encrypted on the private disk and shown only
 * through short-lived links; it is removed some time after the case closes.
 *
 * @property string $public_id
 * @property string|null $path
 * @property Carbon $created_at
 * @property Carbon|null $removed_at
 */
final class DisputePhoto extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected static function booted(): void
    {
        self::creating(function (self $m): void {
            $m->public_id ??= (string) Str::uuid();
            $m->created_at ??= now();
        });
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
