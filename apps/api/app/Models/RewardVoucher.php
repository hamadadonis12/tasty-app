<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A free-delivery voucher a customer bought with points
 * (App\Application\Growth\RewardVouchers).
 *
 * @property int $id
 * @property string $public_id
 * @property int $customer_id
 * @property string $kind
 * @property int $points_spent
 * @property string $status
 * @property Carbon $expires_at
 * @property int|null $order_id
 * @property int|null $amount_minor
 * @property Carbon|null $used_at
 */
class RewardVoucher extends Model
{
    use HasFactory;

    public const FREE_DELIVERY = 'free_delivery';

    public const AVAILABLE = 'available';

    public const USED = 'used';

    public const EXPIRED = 'expired';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'points_spent' => 'integer',
            'amount_minor' => 'integer',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }
}
