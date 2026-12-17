<?php

declare(strict_types=1);

namespace App\Events;

/**
 * Ordering -> Payments: an order being placed is paid, in full or in part,
 * from the customer's wallet (docs/ops/wallet.md).
 *
 * Sent inside the placement transaction, after the order row is written.
 * The wallet takes exactly this amount or refuses (not enough money, the
 * wallet switched off), and a refusal rolls the whole order back: an order
 * is never placed with a wallet part nobody paid.
 */
final class WalletPaymentRequested implements ModuleEvent
{
    public function __construct(
        public readonly int $orderId,
        public readonly int $customerId,
        public readonly ?int $customerUserId,
        public readonly int $amountCentimes,
        public readonly string $currency,
    ) {}
}
