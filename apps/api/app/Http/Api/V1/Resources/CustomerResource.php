<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Resources;

use App\Models\Customer;
use App\Models\CustomerAddress;

/**
 * A customer's own profile.
 *
 * Built as an allow-list. A guest has none of this - no name, no balance, no
 * addresses - and the app is expected to show "Sign in to earn points" rather
 * than a zero that looks like an account.
 */
final class CustomerResource
{
    public static function make(Customer $customer, ?int $loyaltyBalance = null): array
    {
        return [
            'id' => $customer->public_id,
            'first_name' => $customer->first_name,
            'last_name' => $customer->last_name,
            'name' => $customer->name,
            'email' => $customer->email,
            'phone' => $customer->phone,
            'phone_verified' => $customer->isVerified(),
            'default_address_id' => $customer->defaultAddress?->public_id,
            // Null when the caller did not ask for it, rather than a zero that
            // would read as "you have no points".
            'loyalty_balance' => $loyaltyBalance,
        ];
    }

    public static function address(CustomerAddress $address): array
    {
        return [
            'id' => $address->public_id,
            'label' => $address->label,
            // Never empty in the database; the cast reads it nullable (G-71).
            'address' => (string) $address->address,
            'commune' => $address->commune,
            'neighbourhood' => $address->neighbourhood,
            'building' => $address->building,
            'unit' => $address->unit,
            'floor' => $address->floor,
            'landmark' => $address->landmark,
            'instructions' => $address->instructions,
            'lat' => $address->lat,
            'lng' => $address->lng,
            // Returned so the app can show coverage without a second call.
            'h3_cell' => $address->h3_cell,
            'is_default' => $address->is_default,
        ];
    }
}
