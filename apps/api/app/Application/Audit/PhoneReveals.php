<?php

declare(strict_types=1);

namespace App\Application\Audit;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * An administrator pressed "Show number" on a customer's or driver's phone.
 *
 * The console's pages show phone numbers masked ("••••••••4567", the
 * `ContactMask` of NF-169). The full number is only sent back by this, after
 * the caller has checked `admin.contact.reveal`, and every press is on the
 * audit trail as `contact.phone_revealed`: who looked, whose number, from
 * which order (when there is one) and when (the entry's time). Every press,
 * not once in ten minutes as for opening a page: pressing the button is a
 * deliberate act, and rare.
 *
 * Phone numbers are encrypted in the database (G-71), so the number is read
 * through the model, which decrypts it.
 */
final class PhoneReveals
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  Model  $person  the customer or the driver's user account
     * @param  'customer'|'driver'  $whose
     * @param  string|null  $orderReference  the order it was asked from, if any
     */
    public function reveal(Model $person, string $whose, ?User $viewer, ?string $orderReference = null): ?string
    {
        $phone = $person->getAttribute('phone');
        $phone = is_string($phone) && $phone !== '' ? $phone : null;

        if ($phone !== null) {
            $this->audit->record(
                action: 'contact.phone_revealed',
                subject: $person,
                actor: $viewer,
                after: array_filter([
                    'whose' => $whose,
                    'order' => $orderReference,
                ], fn ($v): bool => $v !== null),
            );
        }

        return $phone;
    }
}
