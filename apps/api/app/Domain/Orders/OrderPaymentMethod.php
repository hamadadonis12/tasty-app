<?php

declare(strict_types=1);

namespace App\Domain\Orders;

use App\Domain\Payments\PaymentMethod;

/**
 * How the customer chose to pay at checkout (tracker CA-14).
 *
 * Cash is handed to the driver, or at the counter for a pickup, and needs
 * nothing before the kitchen starts. A mobile-money network is paid up
 * front: the order waits for its payment, and the restaurant does not see it
 * until the provider has confirmed the money moved (tracker RM-21).
 */
enum OrderPaymentMethod: string
{
    case Cash = 'cash';
    case Mpesa = 'mpesa';
    case OrangeMoney = 'orange_money';
    case AirtelMoney = 'airtel_money';

    /** Paid before the restaurant is asked to cook. */
    public function isPrepaid(): bool
    {
        return $this !== self::Cash;
    }

    /** The mobile-money network a payment is started on, or null for cash. */
    public function mobileMoney(): ?PaymentMethod
    {
        return $this === self::Cash ? null : PaymentMethod::from($this->value);
    }

    public function label(): string
    {
        return match ($this) {
            self::Cash => __('Cash'),
            self::Mpesa => 'M-Pesa',
            self::OrangeMoney => 'Orange Money',
            self::AirtelMoney => 'Airtel Money',
        };
    }
}
