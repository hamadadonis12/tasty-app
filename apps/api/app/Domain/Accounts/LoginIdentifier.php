<?php

declare(strict_types=1);

namespace App\Domain\Accounts;

use App\Domain\Customers\PhoneNumber;

/**
 * The account a sign-in names, written one way (audit M1).
 *
 * People sign in with an email address or a phone number, and a phone
 * number can be typed many ways: "089 123 4567", "+243-891234567" and
 * "00243891234567" all reach the same account. The rate limits used to count
 * the text as typed, so every spelling had its own counter and the
 * per-account limits never fired. Sign-in and its limits now share this one
 * rule, so they always agree on which account an attempt is about.
 */
final class LoginIdentifier
{
    /**
     * An email in lower case without surrounding spaces, or a phone number in
     * E.164. Text that is neither is returned trimmed and lower case: it
     * matches no account, but must still count against something.
     */
    public static function normalise(string $identifier): string
    {
        $trimmed = mb_strtolower(trim($identifier));

        if ($trimmed === '' || str_contains($trimmed, '@')) {
            return $trimmed;
        }

        $phone = PhoneNumber::tryParse($trimmed);

        return $phone !== null ? $phone->e164 : $trimmed;
    }

    /** The phone number the identifier names, or null for an email or junk. */
    public static function phone(string $identifier): ?string
    {
        $normalised = self::normalise($identifier);

        return str_starts_with($normalised, '+') ? $normalised : null;
    }
}
