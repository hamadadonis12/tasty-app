<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Orders\OrderPayments;
use App\Application\Orders\OrderStateMachine;
use App\Application\Payments\PaymentService;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use Illuminate\Console\Command;
use Throwable;

/**
 * Orders paid by mobile money whose payment never came (tracker RM-24).
 *
 * Such an order is held: the restaurant never saw it, but it took portions
 * from the shelf, points from the customer and a use of a discount code, and
 * it stops the customer ordering anything else. Past its deadline
 * (payments.order_payment_timeout_minutes) it is cancelled, which gives all
 * of that back and stops any payment still waiting, so a late approval is not
 * taken.
 *
 * A payment the customer is approving on their phone right now is given
 * until the provider's own time runs out (payments:expire-stuck), rather than
 * cancelling the order under them.
 */
final class ExpireUnpaidOrders extends Command
{
    protected $signature = 'orders:expire-unpaid';

    protected $description = 'Cancel mobile-money orders whose payment did not arrive in time, and release what they held';

    public function handle(OrderPayments $orders, PaymentService $payments, OrderStateMachine $stateMachine): int
    {
        $expired = 0;

        foreach ($orders->overdue() as $order) {
            if ($payments->inFlightFor($order)) {
                continue;
            }

            try {
                $stateMachine->transition(
                    $order,
                    OrderStatus::Cancelled,
                    null,
                    'payment_not_received',
                    CancellationReason::PaymentNotReceived,
                );
                $expired++;
            } catch (Throwable $e) {
                // One order that cannot be cancelled must not stop the rest.
                report($e);
            }
        }

        if ($expired > 0) {
            $this->info("{$expired} unpaid order(s) cancelled.");
        }

        return self::SUCCESS;
    }
}
