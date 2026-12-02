<?php

declare(strict_types=1);

namespace App\Domain\Drivers;

enum KycStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Suspended = 'suspended';

    /** Only an approved driver may go online or be offered work. */
    public function permitsWork(): bool
    {
        return $this === self::Approved;
    }

    /**
     * Where a decision may go from here (audit G-157). A rejected driver goes
     * back to "pending" when they send new documents; they are never approved
     * straight from a rejection.
     *
     * @return list<self>
     */
    public function allowedNext(): array
    {
        return match ($this) {
            self::Pending => [self::Approved, self::Rejected, self::Suspended],
            self::Approved => [self::Suspended, self::Rejected],
            self::Suspended => [self::Approved, self::Rejected],
            self::Rejected => [self::Pending],
        };
    }

    public function canMoveTo(self $to): bool
    {
        return in_array($to, $this->allowedNext(), true);
    }

    /** Every decision an administrator makes must carry a reason. */
    public function requiresReason(): bool
    {
        return in_array($this, [self::Rejected, self::Suspended], true);
    }

    public function driverFacingMessage(): string
    {
        return match ($this) {
            self::Pending => __('Your documents are being checked. We will let you know as soon as this is done.'),
            self::Approved => __('Your account is verified.'),
            self::Rejected => __('We could not verify your documents. Please contact TastyLife support.'),
            self::Suspended => __('Your account is on hold. Please contact TastyLife support.'),
        };
    }
}
