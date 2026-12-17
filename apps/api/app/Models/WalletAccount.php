<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * One account in the wallet ledger (docs/ops/wallet.md): a customer's money,
 * or one of the platform's accounts on the other side of each movement.
 *
 * balance_centimes is a copy of the sum of the account's entries, written
 * only by WalletLedger under the row's lock.
 *
 * @property int $balance_centimes
 * @property string $currency
 * @property string $kind
 * @property int|null $customer_id
 * @property string|null $code
 */
final class WalletAccount extends Model
{
    use HasFactory;

    public const CUSTOMER = 'customer';

    public const PLATFORM = 'platform';

    /** Money received from payment providers for top-ups. */
    public const TOPUPS = 'topups';

    /** Wallet money spent on orders (and given back on refunds). */
    public const ORDERS = 'orders';

    /** Corrections made by finance. */
    public const ADJUSTMENTS = 'adjustments';

    protected $guarded = [];

    protected static function booted(): void
    {
        self::creating(fn (self $m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return ['balance_centimes' => 'integer', 'customer_id' => 'integer'];
    }

    /** @return HasMany<WalletEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(WalletEntry::class);
    }
}
