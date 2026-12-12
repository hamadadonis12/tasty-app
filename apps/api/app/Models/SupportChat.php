<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A live support conversation with a customer (close-out). Owned by the
 * Support module.
 */
final class SupportChat extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        self::creating(function (self $m): void {
            $m->public_id ??= (string) Str::uuid();
            $m->reference ??= 'CH-'.strtoupper(Str::random(8));
        });
    }

    protected function casts(): array
    {
        return [
            'assigned_at' => 'datetime',
            'first_response_due_at' => 'datetime',
            'first_responded_at' => 'datetime',
            'last_customer_message_at' => 'datetime',
            'last_agent_message_at' => 'datetime',
            'customer_waiting_since' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /** @return HasMany<SupportChatMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(SupportChatMessage::class)->orderBy('id');
    }

    /**
     * The order the chat is about, when there is one: it decides the city,
     * for administrators limited to cities (tracker B1).
     *
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function isClosed(): bool
    {
        return $this->getAttribute('status') === 'closed';
    }
}
