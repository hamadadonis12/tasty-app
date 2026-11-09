<?php

declare(strict_types=1);

namespace App\Domain\Payments;

/**
 * Where a payment is.
 *
 * pending     created, not yet handed to the provider
 * processing  the provider has it; the customer is approving on their phone
 * succeeded   the provider confirmed the money moved
 * failed      the provider or the customer refused it
 * cancelled   abandoned before it settled
 * refunded    money returned after success
 *
 * Only a signed provider callback can move a payment to succeeded. Nothing
 * the app sends can.
 */
enum PaymentStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';

    /** @return array<int, self> */
    public function allowedNext(): array
    {
        return match ($this) {
            self::Pending => [self::Processing, self::Failed, self::Cancelled],
            self::Processing => [self::Succeeded, self::Failed, self::Cancelled],
            self::Succeeded => [self::Refunded],
            self::Failed, self::Cancelled, self::Refunded => [],
        };
    }

    public function canTransitionTo(self $to): bool
    {
        return in_array($to, $this->allowedNext(), true);
    }

    public function isLive(): bool
    {
        return in_array($this, [self::Pending, self::Processing, self::Succeeded], true);
    }
}
