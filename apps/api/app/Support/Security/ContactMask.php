<?php

declare(strict_types=1);

namespace App\Support\Security;

/**
 * A customer's phone number and email, shown only as much as a list needs
 * (PR #60 review, tracker NF-169).
 *
 * Enough to tell two people apart and to check "your number ends in 4567?"
 * on the phone; the full details are on the customer's own page, where
 * viewing them is audited.
 */
final class ContactMask
{
    private const DOT = '•';

    /** "+243891234567" becomes "••••••••4567": only the last four digits. */
    public static function phone(?string $phone): ?string
    {
        if ($phone === null || $phone === '') {
            return $phone;
        }

        $digits = (string) preg_replace('/\D/', '', $phone);
        $shown = mb_substr($digits, -4);

        return str_repeat(self::DOT, max(4, mb_strlen($digits) - mb_strlen($shown))).$shown;
    }

    /** "didier.mbuyi@example.cd" becomes "d•••@example.cd": the first letter and the domain. */
    public static function email(?string $email): ?string
    {
        if ($email === null || $email === '') {
            return $email;
        }

        $at = mb_strrpos($email, '@');
        if ($at === false || $at === 0) {
            return str_repeat(self::DOT, 3);
        }

        return mb_substr($email, 0, 1).str_repeat(self::DOT, 3).mb_substr($email, $at);
    }
}
