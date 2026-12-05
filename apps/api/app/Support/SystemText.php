<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The language rule for stored reasons (audit NF-054, NF-063).
 *
 * The system stores a code ("no_driver_accepted"); the sentence is chosen
 * when it is shown, in the reader's language. Text a person typed - an
 * owner's note, an administrator's reason - is stored as written and shown
 * as written: render() returns anything that is not a known code untouched,
 * which also keeps rows written before this rule readable.
 */
final class SystemText
{
    /** @return array<string, string> */
    private static function sentences(): array
    {
        return [
            'no_driver_accepted' => __('No driver accepted the order'),
            'order_cancelled' => __('Order cancelled'),
            'handover_locked_max_attempts' => __('Maximum failed handover attempts reached'),
            'otp_locked_too_many_attempts' => __('Too many incorrect codes'),
            'promotion_start_reached' => __('Start time reached'),
            'promotion_end_reached' => __('End time reached'),
            'cancelled_by_customer' => __('Cancelled by the customer'),
            // A delivery the driver could not hand over (FailedDeliveries).
            'delivery_failed_customer_unreachable' => __('Delivery failed: the customer could not be reached'),
            'delivery_failed_wrong_address' => __('Delivery failed: the address was wrong'),
            'delivery_failed_customer_refused' => __('Delivery failed: the customer refused the order'),
            'delivery_failed_unsafe_location' => __('Delivery failed: the address was not safe to reach'),
            'delivery_failed_other' => __('Delivery failed'),
            'delivery_failed_food_returned' => __('Delivery failed; the food went back to the restaurant'),
            'delivery_failed_food_discarded' => __('Delivery failed; the food was thrown away'),
        ];
    }

    public static function render(?string $stored): ?string
    {
        if ($stored === null) {
            return null;
        }

        return self::sentences()[$stored] ?? $stored;
    }

    public static function isCode(string $value): bool
    {
        return array_key_exists($value, self::sentences());
    }
}
