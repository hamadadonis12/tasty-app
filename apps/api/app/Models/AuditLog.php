<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\AuditDetails;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Append-only. Nothing in the application updates or deletes an audit row.
 */
class AuditLog extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(function (self $log): void {
            $log->public_id ??= (string) Str::uuid();
        });

        static::updating(fn () => throw new \LogicException('Audit logs are append-only.'));
        static::deleting(fn () => throw new \LogicException('Audit logs are append-only.'));
    }

    protected function casts(): array
    {
        // Personal values in the details are encrypted (audit G-71).
        return ['before' => AuditDetails::class, 'after' => AuditDetails::class];
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
