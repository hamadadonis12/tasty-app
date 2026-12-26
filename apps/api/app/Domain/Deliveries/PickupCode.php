<?php

declare(strict_types=1);

namespace App\Domain\Deliveries;

/**
 * The four-digit code a driver shows at the counter (portal redesign, Dec
 * 2026): the restaurant sees it on the order page, the driver in the app, and
 * the food goes to the driver whose code matches. Worked out from the
 * delivery and the app's key, so nothing is stored and a reassigned delivery
 * (a new delivery row) gets a new code.
 */
final class PickupCode
{
    public static function for(string $deliveryPublicId): string
    {
        $key = (string) config('app.key');
        $hash = hash_hmac('sha256', 'pickup:'.$deliveryPublicId, $key);

        return str_pad((string) (hexdec(substr($hash, 0, 8)) % 10000), 4, '0', STR_PAD_LEFT);
    }
}
