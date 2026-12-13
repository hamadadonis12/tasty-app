<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\SentEmailFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * One email the platform tried to send, and what became of it (staging
 * report, finding 1). Written by App\Application\Monitoring\SentEmails only.
 *
 * @property string $public_id
 * @property string $recipient_masked
 * @property string $kind
 * @property string $subject
 * @property string $status
 * @property string|null $mailer
 * @property string|null $error
 */
class SentEmail extends Model
{
    /** @use HasFactory<SentEmailFactory> */
    use HasFactory;

    use MassPrunable;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /** Ninety days: long enough to answer "did the invitation go?". */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(90));
    }
}
