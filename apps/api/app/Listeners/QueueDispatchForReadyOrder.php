<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\OrderBecameReady;
use App\Jobs\DispatchReadyOrder;

/**
 * Ready means dispatch, without anybody having to press anything.
 *
 * Until this existed, an order the kitchen marked ready sat on the counter
 * until an operator ran dispatch by hand - and because dispatch is what
 * creates the delivery, nothing in the platform even showed it as waiting.
 * The operator's button in the admin console remains, for intervening.
 */
final class QueueDispatchForReadyOrder
{
    public function handle(OrderBecameReady $event): void
    {
        if (! config('dispatch.auto_dispatch', true)) {
            return;
        }

        DispatchReadyOrder::dispatch($event->orderId);
    }
}
