<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Something taken off an order after it was placed (audit G-131).
 *
 * @property int $id
 * @property string $public_id
 * @property int $order_id
 * @property ?int $order_item_id
 * @property string $item_name
 * @property int $quantity
 * @property string $reason
 * @property ?string $note
 * @property int $amount_centimes
 * @property int $tax_centimes
 * @property string $refund_status
 * @property int $refund_centimes
 * @property ?int $created_by
 * @property ?Carbon $created_at
 */
class OrderAdjustment extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    public const REASONS = ['item_unavailable', 'customer_asked', 'other'];

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $adjustment) => $adjustment->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'amount_centimes' => 'integer',
            'tax_centimes' => 'integer',
            'refund_centimes' => 'integer',
        ];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
