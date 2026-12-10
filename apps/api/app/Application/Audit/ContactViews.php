<?php

declare(strict_types=1);

namespace App\Application\Audit;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * An administrator saw a customer's full phone number or email (NF-169).
 *
 * Lists show them masked (`ContactMask`); the full value is only on an item's
 * own page - the customer's, or a failed delivery's - and each such view is
 * on the audit trail as `customer.contact_viewed`, once per administrator and
 * customer every ten minutes, not on every reload of the page.
 */
final class ContactViews
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @param  Model  $customer  the customer whose details were shown */
    public function seen(Model $customer, ?User $viewer): void
    {
        if ($customer->getAttribute('phone') === null && $customer->getAttribute('email') === null) {
            return;
        }

        if (Cache::add('audit:customer-contact:'.$viewer?->getAuthIdentifier().':'.$customer->getKey(), true, now()->addMinutes(10))) {
            $this->audit->record(action: 'customer.contact_viewed', subject: $customer, actor: $viewer);
        }
    }
}
