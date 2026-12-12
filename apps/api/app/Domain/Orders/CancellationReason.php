<?php

declare(strict_types=1);

namespace App\Domain\Orders;

/**
 * Why an order was cancelled, as the customer is told it (audit NF-026).
 *
 * A fixed list, translated when it is shown. The free text a restaurant
 * typed used to go to the customer word for word, in whatever language and
 * tone it was typed in; it is now an internal note only.
 */
enum CancellationReason: string
{
    // Chosen by the restaurant.
    case ItemUnavailable = 'item_unavailable';
    case KitchenClosed = 'kitchen_closed';
    case TooBusy = 'too_busy';
    case CustomerAsked = 'customer_asked';
    case Other = 'other';

    // Set by the platform.
    case CustomerCancelled = 'customer_cancelled';
    case NotAccepted = 'not_accepted';
    case NoDriver = 'no_driver';
    case Operations = 'operations';
    // The driver could not hand it over and operations closed it (G-131).
    case DeliveryFailed = 'delivery_failed';
    // Paid by mobile money, and the payment never came in time (RM-24).
    case PaymentNotReceived = 'payment_not_received';
    // Ordered for later, and could not be sent to the restaurant at its
    // time: the branch was closed then, or the release came too late (G-124).
    case ScheduleMissed = 'schedule_missed';
    // The customer cancelled it because it was very late, before the driver
    // picked it up, for a full refund (plan S4). The platform's lateness,
    // not the customer's habit: it does not count against them (G-118).
    case LateOrder = 'late_order';

    /** @return array<int, string> the codes a restaurant may choose */
    public static function restaurantChoices(): array
    {
        return [
            self::ItemUnavailable->value,
            self::KitchenClosed->value,
            self::TooBusy->value,
            self::CustomerAsked->value,
            self::Other->value,
        ];
    }

    /** What the customer reads, in the language of the request. */
    public function message(): string
    {
        return match ($this) {
            self::ItemUnavailable => __('The restaurant has run out of something in your order.'),
            self::KitchenClosed => __('The restaurant had to close.'),
            self::TooBusy => __('The restaurant is too busy to prepare your order.'),
            self::CustomerAsked => __('Cancelled at your request.'),
            self::Other => __('The restaurant could not prepare your order.'),
            self::CustomerCancelled => __('You cancelled this order.'),
            self::NotAccepted => __('The restaurant did not accept your order in time.'),
            self::NoDriver => __('No driver was available to deliver your order.'),
            self::Operations => __('TastyLife cancelled this order.'),
            self::DeliveryFailed => __('Your driver could not hand this order over, so it was not delivered.'),
            self::PaymentNotReceived => __('The payment for this order did not arrive in time, so it was not sent to the restaurant.'),
            self::ScheduleMissed => __('Your order for later could not be sent to the restaurant at the time you chose.'),
            self::LateOrder => __('You cancelled this order because it was late. Anything you paid is refunded in full.'),
        };
    }

    /**
     * The reason as staff read it in reports (tracker G-82): short, and
     * about who stopped the order rather than addressed to the customer.
     */
    public function label(): string
    {
        return match ($this) {
            self::ItemUnavailable => __('Something in the order had run out'),
            self::KitchenClosed => __('The restaurant had to close'),
            self::TooBusy => __('The restaurant was too busy'),
            self::CustomerAsked => __('The customer asked the restaurant to cancel'),
            self::Other => __('The restaurant gave another reason'),
            self::CustomerCancelled => __('The customer cancelled in the app'),
            self::NotAccepted => __('The restaurant did not accept it in time'),
            self::NoDriver => __('No driver was available'),
            self::Operations => __('TastyLife staff cancelled it'),
            self::DeliveryFailed => __('The driver could not hand it over'),
            self::PaymentNotReceived => __('The mobile money payment did not arrive'),
            self::ScheduleMissed => __('The order for later could not be sent to the restaurant in time'),
            self::LateOrder => __('The customer cancelled it because it was late'),
        };
    }
}
