<?php

declare(strict_types=1);

namespace App\Application\Payments;

use App\Domain\Accounts\Role;
use App\Domain\Orders\CancellationReason;
use App\Events\OrderCancelled;
use App\Models\Order;
use App\Models\SettlementAdjustment;
use App\Models\User;

/**
 * Payments' side of an order being cancelled (tracker G-181, audit NF-022).
 *
 * Ordering used to call PaymentService itself; it now announces the
 * cancellation and Payments settles the money: a waiting payment is
 * stopped, a completed one flagged for refund. Runs in the cancellation's
 * transaction, which already holds the order row, so the lock order stays
 * (deliveries ->) order -> payment.
 */
final class PaymentsFollowOrder
{
    /** The statement line's code for a restaurant's own cancellation. */
    public const REASON = 'restaurant_cancellation';

    public function __construct(private readonly PaymentService $payments) {}

    public function orderCancelled(OrderCancelled $event): void
    {
        $order = Order::query()->find($event->orderId);

        if ($order !== null) {
            $this->payments->orderCancelled($order);
            $this->chargeRestaurantForItsCancellation($order, $event->actorUserId);
        }
    }

    /**
     * When the restaurant cancels a paid order, the restaurant pays the
     * customer's refund, whatever the reason it gave (owner decision, Dec
     * 2026): a charge on its next Monday statement, for the whole order.
     * An order not paid yet (cash on delivery) costs nothing to give back.
     * Cancellations by TastyLife's staff set who pays themselves
     * (OrderCancelController); the customer's own cancellation is not the
     * restaurant's.
     */
    private function chargeRestaurantForItsCancellation(Order $order, ?int $actorUserId): void
    {
        $code = (string) $order->getAttribute('cancellation_code');
        $actor = $actorUserId === null ? null : User::query()->find($actorUserId);
        $total = (int) $order->getAttribute('total_centimes');

        if ($order->getAttribute('paid_at') === null || $total <= 0
            || ! in_array($code, CancellationReason::restaurantChoices(), true)
            || ! $actor instanceof User || ! $actor->hasAnyRole([Role::RestaurantOwner->value, Role::RestaurantStaff->value])
            || SettlementAdjustment::query()->where('order_id', $order->getKey())->where('reason_code', self::REASON)->exists()) {
            return;
        }

        $restaurantId = (int) ($order->getRelationValue('branch') ?? $order->branch()->withTrashed()->first())?->getAttribute('restaurant_id');
        if ($restaurantId === 0) {
            return;
        }

        SettlementAdjustment::create([
            'party_type' => 'restaurant',
            'restaurant_id' => $restaurantId,
            'currency' => (string) ($order->getAttribute('currency') ?? 'CDF'),
            'amount_minor' => -$total,
            'reason_code' => self::REASON,
            'note' => mb_substr(__('Order :reference cancelled by the restaurant: refund to the customer', ['reference' => (string) $order->getAttribute('reference')]), 0, 500),
            'order_id' => $order->getKey(),
            'created_by' => $actorUserId,
        ]);
    }
}
