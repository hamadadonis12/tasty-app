<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Audit\AuditLogger;
use App\Application\Customers\LoyaltyLedger;
use App\Application\Pricing\DeliveryPricing;
use App\Application\Realtime\EventBus;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Order;
use App\Models\OrderAdjustment;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Taking an item off an order after it was placed (audit G-131).
 *
 * The kitchen accepts an order and then finds it is out of something. Before
 * this its only choice was to cancel the whole order. Now it takes the item
 * (or some of it) off: the order's totals and tax are recomputed, a record
 * says what came off and why, and the customer is told in the app.
 *
 * Money: no payment provider is called. If the customer already paid online
 * the record says a refund of that amount is due, for finance to settle; if
 * the order is paid in cash on delivery, the driver simply collects less.
 */
final class OrderAdjustments
{
    /** Before the driver has the food. */
    public const ADJUSTABLE = [OrderStatus::Placed, OrderStatus::Accepted, OrderStatus::Preparing, OrderStatus::Ready];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly EventBus $events,
    ) {}

    public function takeOff(Order $order, string $orderItemId, int $quantity, string $reason, ?string $note, User $actor): OrderAdjustment
    {
        $adjustment = DB::transaction(function () use ($order, $orderItemId, $quantity, $reason, $note, $actor): OrderAdjustment {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (! in_array($order->status, self::ADJUSTABLE, true)) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, [
                    'from' => $order->status->value,
                    'hint' => __('Items can only be taken off an order before the driver collects it.'),
                ]);
            }

            $item = OrderItem::query()
                ->where('order_id', $order->id)
                ->where('public_id', $orderItemId)
                ->lockForUpdate()
                ->first();

            if ($item === null) {
                throw DomainException::of(ErrorCode::NotFound);
            }

            if ($quantity < 1 || $quantity > $item->quantity) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'quantity' => [__('Take off between 1 and :count.', ['count' => $item->quantity])],
                ]);
            }

            $remaining = (int) OrderItem::query()->where('order_id', $order->id)->sum('quantity') - $quantity;

            // Nothing left is not an adjusted order; it is a cancelled one,
            // with its own reason the customer is shown.
            if ($remaining <= 0) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'quantity' => [__('This would remove everything. Cancel the order instead.')],
                ]);
            }

            $amount = $item->unit_price_centimes * $quantity;
            $totalBefore = (int) $order->total_centimes;
            $taxBefore = (int) $order->getAttribute('tax_centimes');

            if ($quantity === $item->quantity) {
                $item->delete();
            } else {
                $item->forceFill([
                    'quantity' => $item->quantity - $quantity,
                    'line_total_centimes' => $item->line_total_centimes - $amount,
                ])->save();
            }

            $subtotal = max(0, (int) $order->subtotal_centimes - $amount);
            // Every fee the order was charged, as at checkout: the busy-time
            // fee (G-124) stays charged and taxed like the others.
            $fees = (int) $order->delivery_fee_centimes + (int) $order->getAttribute('small_order_fee_centimes')
                + (int) $order->getAttribute('busy_fee_centimes');
            $tax = $this->taxFor($order, $subtotal, $fees);
            $inclusive = (bool) $order->getAttribute('tax_inclusive');
            // Points can pay for food, not for more food than is left.
            $discountBefore = (int) $order->discount_centimes;
            $discount = min($discountBefore, $subtotal);
            $total = max(0, $subtotal + $fees + ($inclusive ? 0 : $tax) - $discount);
            $saved = max(0, $totalBefore - $total);

            /*
             * The discount that no longer fits goes back where it came from
             * (review F6). Points first: a code's share is TastyLife's money,
             * the points are the customer's. They were simply lost before.
             */
            $shrunk = $discountBefore - $discount;
            $codeShare = (int) $order->getAttribute('code_discount_centimes');
            $pointsValueBack = min($shrunk, max(0, $discountBefore - $codeShare));
            $loyalty = app(LoyaltyLedger::class);
            // In proportion to the points actually spent on this order, not
            // their worth at today's rate, which on a dollar order made a
            // partial return a little too large or too small (tracker NF-155).
            $pointsRedeemed = (int) $order->getAttribute('loyalty_points_redeemed');
            $pointsValueBefore = max(0, $discountBefore - $codeShare);
            $pointsBack = $pointsValueBack > 0 && $pointsRedeemed > 0 && $pointsValueBefore > 0
                ? min($pointsRedeemed, (int) round($pointsRedeemed * $pointsValueBack / $pointsValueBefore))
                : 0;
            $returned = $pointsBack > 0 ? $loyalty->returnPart($order, $pointsBack) : null;
            $pointsBack = (int) ($returned?->getAttribute('points') ?? 0);

            $order->forceFill([
                'subtotal_centimes' => $subtotal,
                'tax_centimes' => $tax,
                'discount_centimes' => $discount,
                'code_discount_centimes' => max(0, $codeShare - ($shrunk - $pointsValueBack)),
                'loyalty_points_redeemed' => max(0, (int) $order->getAttribute('loyalty_points_redeemed') - $pointsBack),
                'total_centimes' => $total,
                'adjusted_centimes' => (int) $order->getAttribute('adjusted_centimes') + $saved,
            ])->save();

            $paidOnline = $order->paymentState() === 'paid';

            $adjustment = OrderAdjustment::create([
                'order_id' => $order->id,
                'order_item_id' => $quantity === $item->quantity ? null : $item->id,
                'item_name' => $item->name,
                'quantity' => $quantity,
                'reason' => $reason,
                'note' => $note,
                'amount_centimes' => $amount,
                'tax_centimes' => max(0, $taxBefore - $tax),
                'refund_status' => $paidOnline && $saved > 0 ? 'due' : 'none',
                'refund_centimes' => $paidOnline ? $saved : 0,
                'created_by' => $actor->id,
            ]);

            $this->audit->record('order.adjusted', $order, $actor, $note, before: [
                'total_centimes' => $totalBefore,
            ], after: [
                'total_centimes' => $total,
                'item' => $item->name,
                'quantity' => $quantity,
                'reason' => $reason,
                'refund_status' => $adjustment->refund_status,
                'loyalty_points_returned' => $pointsBack,
            ]);

            $this->events->orderUpdated($order, 'adjusted');
            $this->tellCustomer($order, $item->name, $quantity, $saved, $paidOnline);

            return $adjustment;
        });

        return $adjustment;
    }

    private function taxFor(Order $order, int $subtotal, int $fees): int
    {
        $rate = $order->getAttribute('tax_rate_basis_points');

        if ($rate === null) {
            return 0;
        }

        // The fees are taxed only if they were taxed when the order was
        // placed: the share of tax beyond the food tells us which.
        $inclusive = (bool) $order->getAttribute('tax_inclusive');
        $foodOnly = DeliveryPricing::taxOn((int) $order->subtotal_centimes, (int) $rate, $inclusive);
        $taxedFees = (int) $order->getAttribute('tax_centimes') > $foodOnly;

        return DeliveryPricing::taxOn($subtotal + ($taxedFees ? $fees : 0), (int) $rate, $inclusive);
    }

    private function tellCustomer(Order $order, string $item, int $quantity, int $saved, bool $paidOnline): void
    {
        $userId = $order->customer?->getAttribute('user_id');

        if ($userId === null) {
            return;
        }

        $this->events->notify((int) $userId, 'customer', [
            EventBus::translatable('Your order was changed'),
            $paidOnline
                ? EventBus::translatable(':restaurant ran out of :item (x:quantity) and took it off order :reference. :amount will be refunded.')
                : EventBus::translatable(':restaurant ran out of :item (x:quantity) and took it off order :reference. You pay :amount less.'),
        ], [
            'restaurant' => (string) $order->getRelationValue('branch')?->getRelationValue('restaurant')?->getAttribute('name'),
            'item' => $item,
            'quantity' => (string) $quantity,
            'reference' => (string) $order->reference,
            'amount' => number_format(intdiv($saved, 100), 0, ',', ' ').' '.($order->getAttribute('currency') === 'USD' ? 'USD' : 'FC'),
        ], ['type' => 'order.adjusted', 'order_id' => (string) $order->public_id]);
    }
}
