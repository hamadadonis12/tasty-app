<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Money sent from one customer's wallet to another's
 * (WalletTransfers, docs/ops/wallet.md).
 *
 * @property string $status
 * @property int $amount_centimes
 * @property string $currency
 * @property int $sender_customer_id
 * @property int $recipient_customer_id
 * @property int $confirm_attempts
 * @property Carbon $expires_at
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $reversed_at
 */
final class WalletTransfer extends Model
{
    use HasFactory;

    public const AWAITING = 'awaiting_confirmation';

    public const COMPLETED = 'completed';

    public const CANCELLED = 'cancelled';

    public const EXPIRED = 'expired';

    public const REVERSED = 'reversed';

    protected $guarded = [];

    protected static function booted(): void
    {
        self::creating(fn (self $m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'amount_centimes' => 'integer',
            'sender_customer_id' => 'integer',
            'recipient_customer_id' => 'integer',
            'confirm_attempts' => 'integer',
            'expires_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }
}
