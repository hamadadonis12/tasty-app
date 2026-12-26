<?php

declare(strict_types=1);

namespace App\Domain\Orders;

use Carbon\CarbonImmutable;

/**
 * What the restaurant's chat and calls need to know about an order
 * (OrderContacts): who is on it and whether it is still going.
 */
final readonly class OrderContactFacts
{
    public function __construct(
        public int $id,
        public string $publicId,
        public string $reference,
        public int $branchId,
        public string $branchName,
        public int $customerId,
        public int $customerUserId,
        public string $customerName,
        public ?OrderStatus $status,
        public ?CarbonImmutable $deliveredAt,
        public ?CarbonImmutable $cancelledAt,
    ) {}

    /**
     * Until when the restaurant and the customer may still talk: while the
     * order is going, and the given minutes after it was delivered or
     * cancelled. Null for an order not started (ordered for later).
     */
    public function contactOpenUntil(int $minutesAfter): ?CarbonImmutable
    {
        return match ($this->status) {
            OrderStatus::Scheduled, null => null,
            OrderStatus::Delivered => $this->deliveredAt?->addMinutes($minutesAfter),
            OrderStatus::Cancelled => $this->cancelledAt?->addMinutes($minutesAfter),
            default => CarbonImmutable::now()->addMinutes($minutesAfter),
        };
    }
}
