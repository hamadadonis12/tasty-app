<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Payments\PaymentMethod;
use App\Domain\Payments\PaymentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property PaymentStatus $status
 * @property Carbon|null $refund_required_at
 * @property Carbon|null $refund_requested_at
 * @property Carbon|null $refunded_at
 */
final class Payment extends Model
{
    protected $guarded = [];

    /** Paying for the order (and a tip chosen at checkout). */
    public const FOR_ORDER = 'order';

    /** A tip for the driver, paid after delivery (tracker #54). */
    public const FOR_TIP = 'tip';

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
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(PaymentEvent::class);
    }
}
