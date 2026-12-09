<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A customer's tip for the driver is confirmed (tracker #54): paid after
 * delivery by mobile money. The driver's earnings record it.
 *
 * An event rather than a call because the earnings belong to Fulfilment and
 * the tip arrives through Ordering (docs/architecture/service-boundaries.md).
 * Dispatched after the commit, so a rolled-back confirmation pays nothing.
 */
final class TipConfirmed implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly int $orderId) {}
}
