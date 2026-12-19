<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Localized;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A message from TastyLife to many customers or drivers (tracker G-127, #51).
 * Owned by the Notifications module.
 */
final class Broadcast extends Model
{
    use HasFactory;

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
            'generation' => 'integer',
            'progress_at' => 'datetime',
        ];
    }

    /**
     * Still going out, yet no batch has moved it on for a while
     * (config broadcasts.stalled_after_minutes): its chain of batches has
     * probably stopped, and it may be resumed (PR #60 review, NF-165). A
     * large message that is still making progress is not stalled, however
     * long ago it started.
     */
    public function isStalled(): bool
    {
        if (! in_array($this->getAttribute('status'), ['queued', 'sending'], true)) {
            return false;
        }

        $last = $this->getAttribute('progress_at') ?? $this->getAttribute('started_at') ?? $this->getAttribute('created_at');

        return $last === null
            || $last->lt(now()->subMinutes(max(1, (int) config('broadcasts.stalled_after_minutes', 10))));
    }

    /** @return BelongsTo<City, $this> */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /** The message in a reader's language (App\Support\Localized). */
    public function textFor(?string $locale): array
    {
        // English, Lingala, Swahili or Tshiluba when written (each falls
        // back to French), French for everyone else.
        $locale = (string) $locale;
        $language = str_starts_with($locale, 'en') ? 'en' : (in_array(strtolower(substr($locale, 0, 3) === 'lua' ? 'lua' : substr($locale, 0, 2)), Localized::MORE, true) ? $locale : 'fr');

        return [Localized::text($this, 'title', $language), Localized::text($this, 'body', $language)];
    }
}
