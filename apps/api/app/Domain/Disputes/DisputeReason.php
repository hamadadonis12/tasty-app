<?php

declare(strict_types=1);

namespace App\Domain\Disputes;

/**
 * Why a dispute was opened (audit G-123). A code; words at display time.
 */
enum DisputeReason: string
{
    // Raised by a customer.
    case MissingItems = 'missing_items';
    case WrongItems = 'wrong_items';
    case Quality = 'quality';
    case LateDelivery = 'late_delivery';
    case NotDelivered = 'not_delivered';
    case Overcharged = 'overcharged';

    // Raised by a restaurant.
    case CommissionIncorrect = 'commission_incorrect';
    case OrderNotSettled = 'order_not_settled';
    case CustomerClaimUnfair = 'customer_claim_unfair';

    case Other = 'other';

    /** @return list<string> */
    public static function forParty(string $party): array
    {
        $cases = $party === 'restaurant'
            ? [self::CommissionIncorrect, self::OrderNotSettled, self::CustomerClaimUnfair, self::MissingItems, self::Other]
            : [self::MissingItems, self::WrongItems, self::Quality, self::LateDelivery, self::NotDelivered, self::Overcharged, self::Other];

        return array_map(fn (self $r): string => $r->value, $cases);
    }

    public function label(): string
    {
        return match ($this) {
            self::MissingItems => __('Items missing'),
            self::WrongItems => __('Wrong items'),
            self::Quality => __('Food quality'),
            self::LateDelivery => __('Delivered late'),
            self::NotDelivered => __('Never delivered'),
            self::Overcharged => __('Charged too much'),
            self::CommissionIncorrect => __('Commission is wrong'),
            self::OrderNotSettled => __('Order missing from a statement'),
            self::CustomerClaimUnfair => __('Customer claim is unfair'),
            self::Other => __('Something else'),
        };
    }
}
