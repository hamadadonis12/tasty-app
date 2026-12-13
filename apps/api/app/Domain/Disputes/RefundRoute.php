<?php

declare(strict_types=1);

namespace App\Domain\Disputes;

use Carbon\CarbonInterface;

/**
 * How money agreed on a reported problem reaches the customer (QA D8).
 *
 * - Points: the automatic rules added points to their account, at once.
 * - MobileMoney: they paid by mobile money; finance gives it back to the
 *   same account.
 * - SupportPays: they paid the driver in cash, so there is no account to
 *   refund; support calls them and sends it by mobile money.
 *
 * The same words everywhere it is shown: My cases, the order page, the
 * restaurant's order page and the admin console.
 */
enum RefundRoute: string
{
    case Points = 'points';
    case MobileMoney = 'mobile_money';
    case SupportPays = 'support_pays';

    /** Null when the resolution gives the customer nothing back. */
    public static function for(?string $resolutionCode, bool $paidOnline): ?self
    {
        return match ($resolutionCode) {
            'credit_customer_points' => self::Points,
            'refund_customer' => $paidOnline ? self::MobileMoney : self::SupportPays,
            default => null,
        };
    }

    /** By when the money should be with them; null for points (already there). */
    public function expectedBy(?CarbonInterface $agreedAt): ?CarbonInterface
    {
        if ($agreedAt === null || $this === self::Points) {
            return null;
        }

        $days = $this === self::MobileMoney
            ? (int) config('support.refunds.mobile_money_days', 3)
            : (int) config('support.refunds.cash_days', 2);

        return $agreedAt->copy()->addDays(max(1, $days));
    }
}
