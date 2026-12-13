<?php

declare(strict_types=1);

namespace App\Domain\Disputes;

/**
 * What a customer has already had back on an order (security review).
 *
 * Support (disputes) answers it (Disputes\DisputeMoneyGivenBack); Payments
 * asks before giving a whole payment back from a support chat, which it may
 * not do once a report on the order was settled in points or money: the two
 * together came to more than the customer paid. The interface is in Domain
 * so Payments asks without importing Support code.
 */
interface MoneyGivenBack
{
    /** In the order's minor unit: settled reports, or a payment going back in full. */
    public function onOrder(int $orderId): int;
}
