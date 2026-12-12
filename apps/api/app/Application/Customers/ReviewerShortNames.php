<?php

declare(strict_types=1);

namespace App\Application\Customers;

use App\Domain\Ratings\ReviewerNames;
use App\Models\Customer;

/**
 * Answers the ratings' ReviewerNames port (plan R6): "Amani K.".
 *
 * Only the first word of the first name, and only the first letter of the
 * last name, so a review never carries a full name. A first name with a
 * digit or an "@" in it is someone's number or email typed in the wrong
 * box, and gives no name at all. A deleted account has no first name left
 * (AccountDeletion), so it gives none either.
 */
final class ReviewerShortNames implements ReviewerNames
{
    /** Long enough for any first name; a pasted paragraph is cut. */
    private const MAX_LENGTH = 24;

    public function shortNames(array $customerIds): array
    {
        if ($customerIds === []) {
            return [];
        }

        $names = [];
        Customer::query()->whereIn('id', $customerIds)->get(['id', 'first_name', 'last_name'])
            ->each(function (Customer $customer) use (&$names): void {
                $names[(int) $customer->getKey()] = self::shortName(
                    (string) $customer->getAttribute('first_name'),
                    (string) $customer->getAttribute('last_name'),
                );
            });

        return $names;
    }

    public static function shortName(string $firstName, string $lastName): ?string
    {
        $first = preg_split('/\s+/u', trim($firstName), 2, PREG_SPLIT_NO_EMPTY)[0] ?? '';
        if ($first === '' || preg_match('/[\d@]/u', $first) === 1) {
            return null;
        }

        $first = mb_substr($first, 0, self::MAX_LENGTH);
        $first = mb_strtoupper(mb_substr($first, 0, 1)).mb_substr($first, 1);

        $initial = mb_substr(trim($lastName), 0, 1);

        return preg_match('/^\p{L}$/u', $initial) === 1 ? $first.' '.mb_strtoupper($initial).'.' : $first;
    }
}
