<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Payments\PaymentMethod;
use App\Domain\Payments\PaymentStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int|null $order_id null for a TastyLife Plus payment (purpose "plus")
 * @property PaymentStatus $status
 * @property int|null $order_id null for a wallet top-up
 * @property Carbon|null $refund_required_at
 * @property Carbon|null $refund_requested_at
 * @property Carbon|null $refunded_at
 * @property Carbon|null $late_succeeded_at
 */
final class Payment extends Model
{
    use HasFactory;

    protected $guarded = [];

    /** Paying for the order (and a tip chosen at checkout). */
    public const FOR_ORDER = 'order';

    /** A tip for the driver, paid after delivery (tracker #54). */
    public const FOR_TIP = 'tip';

    /** A TastyLife Plus membership: no order (docs/ops/tastylife-plus.md). */
    public const FOR_PLUS = 'plus';

    /** Money added to the customer's wallet; no order (docs/ops/wallet.md). */
    public const FOR_WALLET_TOPUP = 'wallet_topup';

    protected static function booted(): void
    {
        self::creating(fn (self $p) => $p->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class,
            'method' => PaymentMethod::class,
            'succeeded_at' => 'datetime',
            'refund_required_at' => 'datetime',
            'refund_requested_at' => 'datetime',
            'refunded_at' => 'datetime',
            'late_succeeded_at' => 'datetime',
        ];
    }

    /**
     * Money the provider holds for us that can be given back through it: a
     * payment that succeeded, or one that succeeded after we had given up on
     * it (review F11).
     */
    public function isRefundable(): bool
    {
        return $this->status === PaymentStatus::Succeeded
            || ($this->late_succeeded_at !== null && in_array($this->status, [PaymentStatus::Cancelled, PaymentStatus::Failed], true));
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return HasMany<PaymentEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(PaymentEvent::class);
    }
}
