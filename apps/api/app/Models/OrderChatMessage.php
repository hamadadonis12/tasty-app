<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\OrderChatMessageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One message between a restaurant and an order's driver or customer
 * (RestaurantChat). The text is encrypted at rest; phone numbers and emails
 * were hidden before it was stored. Deleted after 30 days.
 *
 * @property string $public_id
 * @property string $thread 'driver' or 'customer'
 * @property string $sender_role 'restaurant', 'driver' or 'customer'
 * @property string|null $body
 * @property string|null $quick_reply
 * @property bool $masked
 * @property Carbon|null $read_at
 * @property Carbon $created_at
 */
final class OrderChatMessage extends Model
{
    /** @use HasFactory<OrderChatMessageFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    public const THREADS = ['driver', 'customer'];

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
            'body' => 'encrypted',
            'masked' => 'boolean',
            'read_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Delivery, $this> */
    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }
}
