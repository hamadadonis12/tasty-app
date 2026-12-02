<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

/**
 * @property OrderStatus $status
 */
class Order extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(function (self $order): void {
            $order->public_id ??= (string) Str::uuid();
            $order->reference ??= 'TL-'.strtoupper(Str::random(6));
        });
    }

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'allowed_vehicle_types' => 'array',
            'address_snapshot' => 'array',
            'discount_centimes' => 'integer',
            'loyalty_points_redeemed' => 'integer',
            'subtotal_centimes' => 'integer',
            'delivery_fee_centimes' => 'integer',
            'total_centimes' => 'integer',
            'placed_at' => 'datetime',
            'accepted_at' => 'datetime',
            'ready_at' => 'datetime',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withTrashed();
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function address(): BelongsTo
    {
        return $this->belongsTo(CustomerAddress::class, 'customer_address_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class)->orderBy('occurred_at');
    }

    /**
     * The live delivery, if there is one.
     *
     * An order can accumulate terminal deliveries - each reassignment closes
     * one and opens another - so this is explicitly the non-terminal row
     * rather than "the" delivery.
     */
    public function delivery(): HasOne
    {
        return $this->hasOne(Delivery::class)->whereNotIn('stage', [
            DeliveryStage::Delivered->value,
            DeliveryStage::Cancelled->value,
            DeliveryStage::Reassigned->value,
        ]);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }
}
