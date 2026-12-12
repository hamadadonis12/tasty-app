<?php

declare(strict_types=1);

namespace App\Domain\Customers;

/**
 * Why support gave a customer goodwill points (plan S5): a code on the
 * loyalty ledger line, chosen from this list in the admin console.
 *
 * The customer sees the reason as a credit ("Late order credit"); support's
 * own words, kept in the line's note, stay with staff.
 */
enum GoodwillReason: string
{
    case LateOrder = 'late_order';
    case MissingItem = 'missing_item';
    case WrongItem = 'wrong_item';
    case Quality = 'quality';
    case Other = 'other';

    /** The ledger line as the customer reads it. */
    public function customerLabel(): string
    {
        return match ($this) {
            self::LateOrder => __('Late order credit'),
            self::MissingItem => __('Missing item credit'),
            self::WrongItem => __('Wrong item credit'),
            self::Quality => __('Food quality credit'),
            self::Other => __('Credit from TastyLife'),
        };
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return array_map(fn (self $r): string => $r->value, self::cases());
    }
}
