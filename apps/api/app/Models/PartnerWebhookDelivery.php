<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One event sent, or being sent, to one partner endpoint (tracker G-126).
 *
 * @property int $id
 * @property string $public_id
 * @property int $partner_webhook_endpoint_id
 * @property ?int $restaurant_id the restaurant the event is about (no foreign key: another module's)
 * @property string $event_id
 * @property string $event_type
 * @property array<string, mixed> $payload
 * @property string $status
 * @property int $attempts
 * @property ?Carbon $next_attempt_at
 * @property ?int $last_status_code
 * @property ?string $last_error
 * @property ?int $last_duration_ms
 * @property ?Carbon $delivered_at
 * @property ?string $ordering_key sent in order with the other deliveries of the same key (an order)
 */
class PartnerWebhookDelivery extends Model
{
    use HasFactory;

    public const PENDING = 'pending';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const DEAD = 'dead';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $delivery) => $delivery->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'restaurant_id' => 'integer',
            'next_attempt_at' => 'datetime',
            'last_status_code' => 'integer',
            'last_duration_ms' => 'integer',
            'delivered_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<PartnerWebhookEndpoint, $this> */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(PartnerWebhookEndpoint::class, 'partner_webhook_endpoint_id');
    }
}
