<?php

declare(strict_types=1);

namespace App\Domain\Payments;

/** The mobile-money networks customers in Kinshasa pay with. */
enum PaymentMethod: string
{
    case Mpesa = 'mpesa';
    case OrangeMoney = 'orange_money';
    case AirtelMoney = 'airtel_money';
}
