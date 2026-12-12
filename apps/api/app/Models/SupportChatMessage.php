<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** One line of a support chat (close-out). */
final class SupportChatMessage extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected static function booted(): void
    {
        self::creating(fn (self $m) => $m->public_id ??= (string) Str::uuid());
    }

    /** @return BelongsTo<SupportChat, $this> */
    public function chat(): BelongsTo
    {
        return $this->belongsTo(SupportChat::class, 'support_chat_id');
    }
}
