<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Orders\OrderStateMachine;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Models\Order;
use Illuminate\Console\Command;
use Throwable;

/**
 * Orders the restaurant never accepted are cancelled after a while.
 *
 * Without this an ignored order stayed "placed" for ever, and because a
 * customer may only have one active order, they could not order anywhere
 * else either (audit G-137). Points spent are returned by the cancellation.
 */
final class CancelUnacceptedOrders extends Command
{
    protected $signature = 'orders:cancel-unaccepted';

    protected $description = 'Cancel orders no restaurant accepted within orders.accept_within_minutes';

    public function handle(OrderStateMachine $orders): int
    {
        $minutes = (int) config('orders.accept_within_minutes', 15);
        $cancelled = 0;

        // Counted from when the restaurant could see the order: a mobile-money
        // order from its payment, and not at all while it waits for one -
        // orders:expire-unpaid deals with those (tracker RM-21). An order for
        // later from when it was released to the kitchen (G-124).
        Order::where('status', OrderStatus::Placed->value)
            ->visibleToRestaurant()
            ->whereRaw('coalesce(released_at, paid_at, placed_at) < ?', [now()->subMinutes($minutes)])
            ->orderBy('id')
            ->each(function (Order $order) use ($orders, &$cancelled): void {
                try {
                    $orders->transition($order, OrderStatus::Cancelled, null, 'Not accepted by the restaurant in time', CancellationReason::NotAccepted);
                    $cancelled++;
                } catch (Throwable $e) {
                    report($e);
                }
            });

        $this->info("{$cancelled} order(s) cancelled.");

        return self::SUCCESS;
    }
}
