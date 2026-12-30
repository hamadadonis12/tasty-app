<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Ordering -> Support: a restaurant asks TastyLife for another driver on a
 * live delivery ("Change" beside the driver on its order page).
 */
final class DriverChangeAsked
{
    use Dispatchable;

    public function __construct(
        public readonly int $orderId,
        public readonly int $deliveryId,
        public readonly int $userId,
        public readonly string $reason,
        public readonly ?string $note,
    ) {}
}
