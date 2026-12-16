<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\DeliveryEstimates;
use App\Domain\Orders\OrderArrival;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Order;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Cancelling a very late order for a full refund (HungerStation plan S4).
 *
 * A customer may cancel freely only while the restaurant has not accepted
 * the order. After that the kitchen may be cooking, so cancelling is for
 * the restaurant or support - unless the order is very late: once the end
 * of its arrival window is more than orders.late_cancel.grace_minutes (20)
 * behind and the driver has not picked it up, the customer may cancel it
 * themselves. Once it is picked up the food is on its way, and they are
 * offered a support case instead.
 *
 * The window is the one the customer sees (OrderArrival), from the
 * delivery's arrival estimate, asked of Fulfilment (DeliveryEstimates).
 * Before there is an estimate - still cooking, no driver yet - the order
 * counts as promised promise_minutes_without_estimate after it reached the
 * restaurant, so an order stuck in the kitchen is covered too. A pickup
 * order has no arrival window and is left to support.
 *
 * The cancellation is an ordinary one (OrderStateMachine::transition): the
 * same locks and events (OrderCancelling, then OrderCancelled), so the
 * delivery is closed, the driver freed, a mobile-money payment refunded in
 * full through Payments' refund path, points and a discount code given
 * back. The rule is checked again on the locked order, so a driver picking
 * the order up in the meantime wins and the cancellation is refused. It is
 * coded `late_order`, which does not count against the customer the way a
 * customer cancellation does (RiskRules).
 */
final class LateCancellation
{
    /** Accepted by the restaurant and not yet picked up by the driver. */
    private const CANCELLABLE = [OrderStatus::Accepted, OrderStatus::Preparing, OrderStatus::Ready, OrderStatus::Dispatched];

    public function __construct(
        private readonly DeliveryEstimates $estimates,
        private readonly OrderStateMachine $stateMachine,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('orders.late_cancel.enabled', true);
    }

    public static function graceMinutes(): int
    {
        return max(0, (int) config('orders.late_cancel.grace_minutes', 20));
    }

    /**
     * When the order was promised for: the end of its arrival window, or
     * without an estimate, a fixed time after it reached the restaurant.
     */
    public function promisedBy(Order $order): ?CarbonImmutable
    {
        $window = OrderArrival::window($this->estimates->dropoffEta((int) $order->getKey()));

        if ($window !== null) {
            return CarbonImmutable::parse($window['to']);
        }

        $reached = $order->getAttribute('released_at') ?? $order->placed_at ?? $order->created_at;

        return $reached instanceof CarbonInterface
            ? CarbonImmutable::instance($reached)->addMinutes(max(1, (int) config('orders.late_cancel.promise_minutes_without_estimate', 60)))
            : null;
    }

    /**
     * The late rule as the customer's order shows it, or null where it does
     * not apply (not yet accepted - free to cancel anyway -, finished, for
     * later, collected at the counter).
     *
     * @return array{promised_by: string, opens_at: string, available: bool, support_instead: bool, refund_centimes: int}|null
     */
    public function describe(Order $order, ?CarbonInterface $now = null): ?array
    {
        if (! self::enabled() || ! $this->applies($order)) {
            return null;
        }

        $promised = $this->promisedBy($order);
        if ($promised === null) {
            return null;
        }

        $opens = $promised->addMinutes(self::graceMinutes());
        $late = CarbonImmutable::instance($now ?? now())->greaterThanOrEqualTo($opens);
        $pickedUp = $order->status === OrderStatus::PickedUp;

        return [
            'promised_by' => $promised->toIso8601String(),
            // From when "Cancel and get a refund" is offered.
            'opens_at' => $opens->toIso8601String(),
            'available' => $late && ! $pickedUp,
            // Late, but the food is on its way: a support case, not a cancel.
            'support_instead' => $late && $pickedUp,
            // What comes back: everything paid up front. A cash order has
            // been paid nothing yet.
            // The wallet part goes back to the wallet with the rest.
            'refund_centimes' => $order->getAttribute('paid_at') !== null ? OrderTips::amountDue($order) : $order->walletPaid(),
        ];
    }

    public function allows(Order $order, ?CarbonInterface $now = null): bool
    {
        return ($this->describe($order, $now)['available'] ?? false) === true;
    }

    /**
     * Cancel a very late order for its customer. Refused, with the reason in
     * `hint`, when it is not late enough yet or the driver already has it.
     */
    public function cancel(Order $order, User $customer, ?string $reason = null): Order
    {
        $check = function (Order $current): bool {
            if ($current->status === OrderStatus::PickedUp) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, [
                    'from' => $current->status->value,
                    'to' => OrderStatus::Cancelled->value,
                    'hint' => 'picked_up',
                    'support_instead' => true,
                ], __('Your driver has already picked up this order. Contact TastyLife support about it.'));
            }

            if (! $this->allows($current)) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, [
                    'from' => $current->status->value,
                    'to' => OrderStatus::Cancelled->value,
                    'hint' => 'not_late_enough',
                    'opens_at' => $this->describe($current)['opens_at'] ?? null,
                ], __('The restaurant has already accepted this order. Contact TastyLife support to cancel it.'));
            }

            return true;
        };

        $check($order);

        return $this->stateMachine->transition(
            $order,
            OrderStatus::Cancelled,
            $customer,
            trim((string) $reason) ?: 'late_order_cancelled_by_customer',
            CancellationReason::LateOrder,
            // Again on the locked order (review F3): the driver may pick it
            // up, or a new estimate move the window, in between.
            $check,
        );
    }

    private function applies(Order $order): bool
    {
        if ($order->isScheduled() || $order->isPickup()) {
            return false;
        }

        return in_array($order->status, [...self::CANCELLABLE, OrderStatus::PickedUp], true);
    }
}
