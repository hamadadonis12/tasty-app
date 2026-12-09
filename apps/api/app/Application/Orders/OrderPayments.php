<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Realtime\EventBus;
use App\Domain\Orders\OrderStatus;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * An order paid by mobile money, from the order's side (tracker RM-21, RM-24).
 *
 * Such an order is placed held: the customer has it, the restaurant does not
 * see it and nothing may start it. When the provider confirms the money, the
 * payments module tells this class, and the order is released to its
 * restaurant as a new order. An order whose payment never comes is cancelled
 * by `orders:expire-unpaid` once its deadline has passed.
 *
 * Cash orders never pass through here: they reach the restaurant at once,
 * as they always have.
 */
final class OrderPayments
{
    public function __construct(private readonly EventBus $events) {}

    /** The deadline for paying an order placed now. */
    public static function dueAt(): CarbonImmutable
    {
        return CarbonImmutable::now()->addMinutes(max(1, (int) config('payments.order_payment_timeout_minutes', 15)));
    }

    /**
     * The provider confirmed the money for this order.
     *
     * Safe to call twice: the second call finds the order already paid and
     * changes nothing. An order that was cancelled meanwhile is not released;
     * the payments module has already flagged that money to go back.
     */
    public function paid(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            $order = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if ($order->getAttribute('paid_at') !== null || $order->status === OrderStatus::Cancelled) {
                return;
            }

            $wasHeld = $order->isAwaitingPayment();
            $order->forceFill(['paid_at' => now()])->save();

            // Released: the restaurant is told about it as a new order, and
            // the time it has to accept starts now (orders:cancel-unaccepted
            // counts from paid_at).
            if ($wasHeld && $order->status === OrderStatus::Placed) {
                $this->events->orderChanged($order, null, OrderStatus::Placed->value);
            }
        });
    }

    /**
     * Orders whose time to pay has run out, oldest first.
     *
     * @return Collection<int, Order>
     */
    public function overdue(int $limit = 500): Collection
    {
        return Order::query()
            // An order for later waits for its payment like any other (G-124).
            ->whereIn('status', [OrderStatus::Placed->value, OrderStatus::Scheduled->value])
            ->whereNull('paid_at')
            ->whereNotNull('payment_due_at')
            ->where('payment_due_at', '<', now())
            ->orderBy('payment_due_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }
}
