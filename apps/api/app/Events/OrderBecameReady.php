<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The kitchen has finished an order and it needs a driver.
 *
 * Dispatched after the commit, so a transition that rolls back never starts
 * dispatch for an order that is not, in fact, ready.
 */
final class OrderBecameReady implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly int $orderId) {}
}
