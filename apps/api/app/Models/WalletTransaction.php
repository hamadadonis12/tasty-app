<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * One movement of money in the wallet ledger. Written once: the database
 * refuses an update or a delete, and so does this model.
 *
 * @property string $type
 * @property int $amount_centimes
 * @property string $currency
 * @property array<string, mixed>|null $details
 */
final class WalletTransaction extends Model
{
    use HasFactory;

    public const TOPUP = 'topup';

    public const ORDER_PAYMENT = 'order_payment';

    public const ORDER_REFUND = 'order_refund';

    public const TRANSFER = 'transfer';

    public const TRANSFER_REVERSAL = 'transfer_reversal';

    public const ADJUSTMENT = 'adjustment';

    public const TYPES = [self::TOPUP, self::ORDER_PAYMENT, self::ORDER_REFUND, self::TRANSFER, self::TRANSFER_REVERSAL, self::ADJUSTMENT];

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected static function booted(): void
    {
        self::creating(fn (self $m) => $m->public_id ??= (string) Str::uuid());
        self::updating(fn () => throw new \LogicException('The wallet ledger is written once.'));
        self::deleting(fn () => throw new \LogicException('The wallet ledger is written once.'));
    }

    protected function casts(): array
    {
        return ['amount_centimes' => 'integer', 'details' => 'array', 'created_at' => 'datetime'];
    }

    /** @return HasMany<WalletEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(WalletEntry::class);
    }
}
