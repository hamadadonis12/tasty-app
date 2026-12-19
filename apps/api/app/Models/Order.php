<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\EncryptedAddressJson;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderPaymentMethod;
use App\Domain\Orders\OrderStatus;
use App\Domain\Payments\PaymentStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

/**
 * @property OrderStatus $status
 * @property array<string, mixed>|null $address_snapshot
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
            // The street and directions encrypted, the area readable (G-71).
            'address_snapshot' => EncryptedAddressJson::class,
            'discount_centimes' => 'integer',
            'loyalty_points_redeemed' => 'integer',
            'subtotal_centimes' => 'integer',
            'delivery_fee_centimes' => 'integer',
            'total_centimes' => 'integer',
            'placed_at' => 'datetime',
            'accepted_at' => 'datetime',
            // Accepted by the branch's automatic acceptance, and with what
            // preparation time (restaurant ops, item 3).
            'auto_accepted_at' => 'datetime',
            'preparation_minutes' => 'integer',
            'ready_at' => 'datetime',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cash_collected_at' => 'datetime',
            'cash_collected_centimes' => 'integer',
            'small_order_fee_centimes' => 'integer',
            'busy_fee_centimes' => 'integer',
            'busy_fee_driver_share_centimes' => 'integer',
            'tax_centimes' => 'integer',
            'tax_rate_basis_points' => 'integer',
            'tax_inclusive' => 'boolean',
            'adjusted_centimes' => 'integer',
            'delivery_failed_at' => 'datetime',
            'risk_hold_at' => 'datetime',
            'risk_released_at' => 'datetime',
            'code_discount_centimes' => 'integer',
            'offer_discount_centimes' => 'integer',
            'offer_terms' => 'array',
            'payment_method' => OrderPaymentMethod::class,
            'payment_due_at' => 'datetime',
            'paid_at' => 'datetime',
            'scheduled_for' => 'datetime',
            'released_at' => 'datetime',
            'scheduled_travel_minutes' => 'integer',
            'tip_centimes' => 'integer',
            'tip_added_at' => 'datetime',
            'leave_at_door' => 'boolean',
            // What the kitchen said when it accepted (close-out).
            'estimated_ready_at' => 'datetime',
            'estimated_arrival_at' => 'datetime',
            'promised_arrival_at' => 'datetime',
        ];
    }

    /** How the customer chose to pay at checkout (tracker CA-14). */
    public function paymentMethod(): OrderPaymentMethod
    {
        $method = $this->getAttribute('payment_method');

        return $method instanceof OrderPaymentMethod ? $method : (OrderPaymentMethod::tryFrom((string) $method) ?? OrderPaymentMethod::Cash);
    }

    /**
     * Paid by mobile money and not paid yet (tracker RM-21).
     *
     * The restaurant does not see such an order and nothing may start it:
     * it is cancelled if the payment never arrives.
     */
    public function isAwaitingPayment(): bool
    {
        return $this->getAttribute('payment_due_at') !== null && $this->getAttribute('paid_at') === null;
    }

    /**
     * Orders a restaurant may see: everything except an order still waiting
     * for its mobile-money payment.
     *
     * @param  Builder<self>  $query
     */
    public function scopeVisibleToRestaurant(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->whereNull('payment_due_at')->orWhereNotNull('paid_at'));
    }

    /** Ordered for later and not yet released to the restaurant (G-124). */
    public function isScheduled(): bool
    {
        return $this->status === OrderStatus::Scheduled;
    }

    /** The customer collects it; no driver, no delivery fee (audit G-131). */
    public function isPickup(): bool
    {
        return $this->getAttribute('fulfilment') === 'pickup';
    }

    /** Waiting for an administrator before dispatch (audit G-118). */
    public function isOnRiskHold(): bool
    {
        return $this->getAttribute('risk_hold_at') !== null && $this->getAttribute('risk_released_at') === null;
    }

    /** @return HasMany<OrderAdjustment, $this> */
    public function adjustments(): HasMany
    {
        return $this->hasMany(OrderAdjustment::class)->orderBy('id');
    }

    /** @return HasMany<DeliveryFailure, $this> */
    public function failures(): HasMany
    {
        return $this->hasMany(DeliveryFailure::class)->orderBy('id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withTrashed();
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * The discount code used on this order, if any (G-127). Settlements read
     * the restaurant's part of a restaurant-funded voucher through it.
     *
     * @return HasOne<DiscountRedemption, $this>
     */
    public function discountRedemption(): HasOne
    {
        return $this->hasOne(DiscountRedemption::class);
    }

    /** @return BelongsTo<CustomerAddress, $this> */
    public function address(): BelongsTo
    {
        return $this->belongsTo(CustomerAddress::class, 'customer_address_id');
    }

    /** @return HasMany<OrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /** @return HasMany<OrderEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class)->orderBy('occurred_at')->orderBy('id');
    }

    /**
     * The live delivery, if there is one.
     *
     * An order can accumulate terminal deliveries - each reassignment closes
     * one and opens another - so this is explicitly the non-terminal row
     * rather than "the" delivery.
     *
     * @return HasOne<Delivery, $this>
     */
    public function delivery(): HasOne
    {
        return $this->hasOne(Delivery::class)->whereNotIn('stage', [
            DeliveryStage::Delivered->value,
            DeliveryStage::Cancelled->value,
            DeliveryStage::Reassigned->value,
        ]);
    }

    /** @return HasMany<Delivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }

    /** @return HasOne<OrderRating, $this> */
    public function rating(): HasOne
    {
        return $this->hasOne(OrderRating::class);
    }

    /** @return HasMany<Dispute, $this> */
    public function disputes(): HasMany
    {
        return $this->hasMany(Dispute::class);
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * Whether the order has been paid for, for the kitchen and operations
     * (audit NF-023): 'paid', 'awaiting_payment', 'refund_required',
     * 'refunded', or 'cash_on_delivery' when no mobile-money payment was ever
     * started.
     */
    public function paymentState(): string
    {
        // The order's own payments; a tip paid after delivery is not how
        // the order was paid (tracker #54).
        $latest = Payment::query()->where('order_id', $this->id)->where('purpose', Payment::FOR_ORDER)->orderByDesc('id')->first();

        // Chosen to pay by mobile money and not paid yet (tracker RM-21),
        // whatever became of any attempt so far.
        if ($this->isAwaitingPayment() && $latest?->refund_required_at === null) {
            return 'awaiting_payment';
        }

        if ($latest === null) {
            // Paid in full from the wallet, whatever the way to pay said.
            $paid = $this->getAttribute('paid_at') !== null && ($this->paymentMethod()->isPrepaid() || $this->walletPaid() > 0);

            return $paid ? 'paid' : 'cash_on_delivery';
        }

        // Given back through the provider (tracker RM-21).
        if ($latest->status === PaymentStatus::Refunded) {
            return 'refunded';
        }

        if ($latest->refund_required_at !== null) {
            return 'refund_required';
        }

        return match ($latest->status) {
            PaymentStatus::Succeeded => 'paid',
            PaymentStatus::Pending, PaymentStatus::Processing => 'awaiting_payment',
            default => 'cash_on_delivery',
        };
    }

    /**
     * The cash the driver (or the counter, for a pickup) must take for this
     * order, in its currency (audit G-109, review F2).
     *
     * Decided from the way to pay chosen at checkout and a payment that
     * actually succeeded, never from one still pending: a cash order whose
     * online attempt is waiting, or failed, still has its whole total to
     * collect. Older orders that were paid online before the way to pay was
     * recorded have a succeeded payment and nothing to collect.
     */
    public function cashToCollect(): int
    {
        // The part paid from the wallet at checkout is not collected again
        // (docs/ops/wallet.md).
        return $this->paysInCash() ? max(0, (int) $this->getAttribute('total_centimes') - $this->walletPaid()) : 0;
    }

    /** What the customer paid from their wallet at checkout (docs/ops/wallet.md). */
    public function walletPaid(): int
    {
        return (int) ($this->getAttribute('wallet_paid_centimes') ?? 0);
    }

    /**
     * Paid in cash at the door: a cash order that nobody paid online. A
     * tip paid after delivery is not how the order was paid (tracker #54),
     * so only the order's own payments count.
     */
    public function paysInCash(): bool
    {
        if ($this->paymentMethod()->isPrepaid()) {
            return false;
        }

        // Only the order's own payments count; read from the payments already
        // loaded when a list was built with them (statements, reconciliation):
        // one query for all, not one per order (PR #50 review).
        $paidOnline = $this->relationLoaded('payments')
            ? $this->getRelation('payments')->contains(fn (Payment $p): bool => $p->getAttribute('purpose') === Payment::FOR_ORDER && $p->status === PaymentStatus::Succeeded && $p->refund_required_at === null)
            : Payment::query()
                ->where('order_id', $this->id)
                ->where('purpose', Payment::FOR_ORDER)
                ->where('status', PaymentStatus::Succeeded)
                ->whereNull('refund_required_at')
                ->exists();

        return ! $paidOnline;
    }

    /**
     * Cash the restaurant took itself, at the counter (review F1): set
     * against what its statement pays. A pickup closed before this was
     * recorded counts if it was a cash order nobody paid online.
     */
    public function cashHeldByRestaurant(): int
    {
        if ($this->getAttribute('cash_collected_by') === 'restaurant') {
            return (int) $this->getAttribute('cash_collected_centimes');
        }

        if ($this->getAttribute('cash_collected_at') === null && $this->isPickup() && $this->status === OrderStatus::Delivered) {
            return $this->cashToCollect();
        }

        return 0;
    }

    /**
     * Where this order goes: the copy taken when it was placed.
     *
     * Dispatch and the driver used to read the customer's live saved address,
     * so editing it sent the driver somewhere new and deleting it broke
     * dispatch and the driver's offer list (audit G-136). Orders from before
     * the copy existed fall back to the saved address.
     *
     * @return array{address: ?string, commune: ?string, neighbourhood: ?string, instructions: ?string, landmark: ?string, lat: ?float, lng: ?float}
     */
    public function dropoff(): array
    {
        $snapshot = is_array($this->address_snapshot) ? $this->address_snapshot : [];
        $live = $snapshot === [] ? $this->address : null;

        $pick = fn (string $key) => $snapshot[$key] ?? $live?->{$key};

        $lat = $pick('lat');
        $lng = $pick('lng');

        return [
            'address' => $pick('address'),
            'commune' => $pick('commune'),
            'neighbourhood' => $pick('neighbourhood'),
            'instructions' => $pick('instructions'),
            'landmark' => $pick('landmark'),
            'lat' => $lat === null ? null : (float) $lat,
            'lng' => $lng === null ? null : (float) $lng,
        ];
    }

    /**
     * The part of town, for a driver who has not accepted yet (audit NF-103).
     *
     * "Home" or "Work" told a driver nothing about where the job is.
     */
    public function dropoffArea(): string
    {
        $dropoff = $this->dropoff();

        return (string) ($dropoff['neighbourhood'] ?: ($dropoff['commune'] ?: __('Customer address')));
    }
}
