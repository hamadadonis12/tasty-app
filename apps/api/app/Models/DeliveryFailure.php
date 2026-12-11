<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A delivery the driver could not hand over (audit G-131).
 *
 * @property int $id
 * @property string $public_id
 * @property int $delivery_id
 * @property int $order_id
 * @property ?int $driver_id
 * @property string $reason
 * @property ?string $note
 * @property ?string $evidence_path
 * @property ?float $lat
 * @property ?float $lng
 * @property string $food_instruction
 * @property Carbon $reported_at
 * @property string $status
 * @property ?string $resolution_note
 * @property bool $refund_due
 * @property ?int $resolved_by
 * @property ?Carbon $resolved_at
 */
class DeliveryFailure extends Model
{
    use HasFactory;

    public const REASONS = ['customer_unreachable', 'wrong_address', 'customer_refused', 'unsafe_location', 'other'];

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $failure) => $failure->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'reported_at' => 'datetime',
            'resolved_at' => 'datetime',
            'refund_due' => 'boolean',
            'lat' => 'float',
            'lng' => 'float',
        ];
    }

    /** @return BelongsTo<Delivery, $this> */
    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<Driver, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    /** @return BelongsTo<User, $this> */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }
}
