<?php

declare(strict_types=1);

namespace App\Domain\Customers;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;

/**
 * A phone number in one canonical shape.
 *
 * Everything stores and compares E.164. Without normalising, "0900000001",
 * "+243 900 000 001" and "243900000001" are three different customers to the
 * database and one person to the world - which means a duplicate-account
 * check that passes, an OTP sent to a number nobody is watching, and a
 * rate limit that counts to three instead of one.
 */
final class PhoneNumber
{
    /** DR Congo. The demo operates in Kinshasa. */
    private const DEFAULT_COUNTRY_CODE = '243';

    private function __construct(public readonly string $e164) {}

    public static function parse(string $input, string $countryCode = self::DEFAULT_COUNTRY_CODE): self
    {
        $digits = preg_replace('/[^0-9+]/', '', $input) ?? '';

        if ($digits === '') {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'phone' => [__('Enter a mobile number.')],
            ]);
        }

        // Already international.
        if (str_starts_with($digits, '+')) {
            $national = substr($digits, 1);
        } elseif (str_starts_with($digits, '00')) {
            $national = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            // A local number: drop the trunk prefix and add the country code.
            $national = $countryCode.substr($digits, 1);
        } elseif (str_starts_with($digits, $countryCode)) {
            $national = $digits;
        } else {
            $national = $countryCode.$digits;
        }

        $national = preg_replace('/[^0-9]/', '', $national) ?? '';

        // "+243 0812..." is a common way to write a local number with the
        // country code in front; the trunk 0 does not belong there. Without
        // this the same person had two different numbers (audit G-11).
        if (str_starts_with($national, $countryCode.'0')) {
            $national = $countryCode.substr($national, strlen($countryCode) + 1);
        }

        // Loose bounds rather than a per-country rule: rejecting a valid
        // number is worse than accepting an unusual one, because the SMS that
        // never arrives is the only feedback the person gets.
        if (strlen($national) < 8 || strlen($national) > 15) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'phone' => [__('That does not look like a mobile number.')],
            ]);
        }

        return new self('+'.$national);
    }

    public static function tryParse(string $input): ?self
    {
        try {
            return self::parse($input);
        } catch (DomainException) {
            return null;
        }
    }

    /** For display and for logs that must not carry a whole number. */
    public function masked(): string
    {
        return '••••'.substr($this->e164, -4);
    }

    public function __toString(): string
    {
        return $this->e164;
    }
}
