<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a wallet transaction: money added to (positive) or taken from
 * (negative) one account. A transaction's lines add up to zero. Written
 * once.
 *
 * @property int $amount_centimes
 * @property int $balance_after_centimes
 */
final class WalletEntry extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected static function booted(): void
    {
        self::updating(fn () => throw new \LogicException('The wallet ledger is written once.'));
        self::deleting(fn () => throw new \LogicException('The wallet ledger is written once.'));
    }

    protected function casts(): array
    {
        return ['amount_centimes' => 'integer', 'balance_after_centimes' => 'integer', 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<WalletTransaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class, 'wallet_transaction_id');
    }

    /** @return BelongsTo<WalletAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(WalletAccount::class, 'wallet_account_id');
    }
}
