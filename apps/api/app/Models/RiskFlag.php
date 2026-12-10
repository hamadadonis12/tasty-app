<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Something a risk rule noticed, for an administrator to look at (audit G-118).
 *
 * @property int $id
 * @property string $public_id
 * @property string $rule
 * @property string $subject_type
 * @property string $subject_key
 * @property ?int $customer_id
 * @property ?int $driver_id
 * @property ?int $order_id
 * @property ?array<string, mixed> $details
 * @property string $status
 * @property ?string $resolution_note
 * @property ?int $resolved_by
 * @property ?Carbon $resolved_at
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class RiskFlag extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $flag) => $flag->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return ['details' => 'array', 'resolved_at' => 'datetime'];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<Driver, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<User, $this> */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
