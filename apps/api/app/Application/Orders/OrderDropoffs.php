<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Domain\Deliveries\DropoffPoints;
use Illuminate\Support\Facades\DB;

/**
 * Answers Fulfilment's DropoffPoints port (plan D1) from the order's copy of
 * the delivery address.
 *
 * Read from the stored JSON as it is: the map point is kept readable (see
 * EncryptedAddressJson), so nothing encrypted is decrypted, on a path a
 * driver's phone calls every few seconds.
 */
final class OrderDropoffs implements DropoffPoints
{
    public function for(int $orderId): ?array
    {
        $row = DB::table('orders')->where('id', $orderId)->first(['fulfilment', 'address_snapshot']);

        if ($row === null || ($row->fulfilment ?? 'delivery') === 'pickup') {
            return null;
        }

        $address = json_decode((string) $row->address_snapshot, true);
        $lat = is_array($address) ? ($address['lat'] ?? null) : null;
        $lng = is_array($address) ? ($address['lng'] ?? null) : null;

        if (! is_numeric($lat) || ! is_numeric($lng)) {
            return null;
        }

        return ['lat' => (float) $lat, 'lng' => (float) $lng];
    }
}
