<?php

declare(strict_types=1);

namespace App\Application\Disputes;

use App\Domain\Disputes\MoneyGivenBack;

/** Answers MoneyGivenBack from the order's reports and payments (Disputes::givenBack). */
final class DisputeMoneyGivenBack implements MoneyGivenBack
{
    public function onOrder(int $orderId): int
    {
        return Disputes::givenBackOn($orderId);
    }
}
