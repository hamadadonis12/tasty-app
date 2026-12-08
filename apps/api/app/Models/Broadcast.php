<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A message from TastyLife to many customers or drivers (tracker G-127, #51).
 * Owned by the Notifications module.
 */
final class Broadcast extends Model
{
    protected $guarded = [];

    protected static function booted(): void
    {
        self::creating(fn (self $m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'expected_recipients' => 'integer',
            'recipients' => 'integer',
            'phones' => 'integer',
            'batches_done' => 'integer',
            'cursor_user_id' => 'integer',
        ];
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /** The message in a reader's language: English, or French for everyone else. */
    public function textFor(?string $locale): array
    {
        return str_starts_with((string) $locale, 'en')
            ? [(string) $this->getAttribute('title_en'), (string) $this->getAttribute('body_en')]
            : [(string) $this->getAttribute('title_fr'), (string) $this->getAttribute('body_fr')];
    }
}
