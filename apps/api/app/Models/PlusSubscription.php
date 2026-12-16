<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One customer's TastyLife Plus membership (App\Application\Growth\PlusMembership).
 *
 * @property int $id
 * @property string $public_id
 * @property int $customer_id
 * @property int $plus_plan_id
 * @property string $status
 * @property string $source
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property bool $cancel_at_period_end
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $ended_at
 * @property string|null $end_reason
 * @property Carbon|null $renewal_requested_at
 * @property Carbon|null $reminded_at
 * @property int $price_minor
 * @property string $currency
 * @property string|null $payment_method
 * @property int|null $granted_by
 * @property string|null $note
 * @property Carbon $created_at
 */
class PlusSubscription extends Model
{
    use HasFactory;

    public const PENDING_PAYMENT = 'pending_payment';

    public const ACTIVE = 'active';

    public const EXPIRED = 'expired';

    public const FAILED = 'failed';

    public const PAID = 'paid';

    public const TRIAL = 'trial';

    public const GIFT = 'gift';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'ended_at' => 'datetime',
            'renewal_requested_at' => 'datetime',
            'reminded_at' => 'datetime',
            'cancel_at_period_end' => 'boolean',
            'price_minor' => 'integer',
        ];
    }

    /** @return BelongsTo<PlusPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(PlusPlan::class, 'plus_plan_id');
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** Running now: active and inside its period. */
    public function isLive(?Carbon $at = null): bool
    {
        $at ??= Carbon::now();

        return $this->status === self::ACTIVE
            && $this->starts_at !== null && $this->starts_at->lte($at)
            && $this->ends_at !== null && $this->ends_at->gt($at);
    }
}
