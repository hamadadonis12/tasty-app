<?php

declare(strict_types=1);

namespace App\Application\Customers;

use App\Models\CustomerAddress;

/**
 * Changes to a customer's saved addresses made on their behalf by other
 * parts of the API (audit NF-055): order placement keeps the delivery
 * instructions typed at checkout for next time, through here rather than by
 * writing the customers module's table itself.
 */
final class AddressBook
{
    public function rememberInstructions(CustomerAddress $address, string $instructions): void
    {
        $address->forceFill(['instructions' => mb_substr($instructions, 0, 500)])->save();
    }
}
