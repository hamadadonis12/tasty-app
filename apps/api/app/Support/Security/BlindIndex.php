<?php

declare(strict_types=1);

namespace App\Support\Security;

use RuntimeException;

/**
 * A keyed fingerprint of a value that is stored encrypted (tracker G-71).
 *
 * The phone number column holds ciphertext that changes every time it is
 * written, so the database cannot compare it. Beside it sits this
 * fingerprint: an HMAC-SHA256 of the kind of value and the number in its
 * one canonical shape (E.164), keyed with BLIND_INDEX_KEY. The same number always gives the same
 * fingerprint, so "find the account for +243..." and "is this number already
 * taken?" (a unique index) still work; without the key, the fingerprint says
 * nothing about the number.
 *
 * Only exact matches are possible. "Numbers containing 1234" cannot be
 * searched any more, by design.
 */
final class BlindIndex
{
    /** The fingerprint of a phone number under the current key. */
    public static function phone(?string $phone): ?string
    {
        $normalised = self::normalisePhone($phone);

        return $normalised === null ? null : self::of('phone', $normalised);
    }

    /**
     * Every fingerprint the number may be stored under: the current key and,
     * during a rotation, the previous one.
     *
     * @return list<string>
     */
    public static function phoneCandidates(string $phone): array
    {
        $normalised = self::normalisePhone($phone);

        return $normalised === null ? [] : self::candidates('phone', $normalised);
    }

    /**
     * The fingerprint of any other value to be found by exact match while
     * stored encrypted - a mobile-money number, an email. The caller
     * normalises first (one canonical shape, or two spellings give two
     * fingerprints). `$kind` keeps fingerprints of different kinds of value
     * apart: the same digits as a phone and as an account number do not
     * give the same fingerprint. The pattern for a new column is in
     * docs/security/encryption.md.
     */
    public static function of(string $kind, string $normalised): string
    {
        return self::hmac($kind, $normalised, self::key());
    }

    /**
     * @return list<string> under the current key and, during a rotation, the previous one
     */
    public static function candidates(string $kind, string $normalised): array
    {
        $hashes = [self::hmac($kind, $normalised, self::key())];
        $previous = self::previousKey();

        if ($previous !== null) {
            $hashes[] = self::hmac($kind, $normalised, $previous);
        }

        return array_values(array_unique($hashes));
    }

    /**
     * Digits and a leading "+" only. Numbers reach this already in E.164
     * (App\Domain\Customers\PhoneNumber); this only makes sure spaces or
     * dashes from an older row never give a second fingerprint.
     */
    public static function normalisePhone(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $normalised = (string) preg_replace('/[^0-9+]/', '', $phone);

        return $normalised === '' ? null : $normalised;
    }

    private static function hmac(string $kind, string $value, string $key): string
    {
        return hash_hmac('sha256', $kind."\0".$value, $key);
    }

    private static function key(): string
    {
        $configured = self::decode(config('privacy.blind_index_key'));

        if ($configured !== null) {
            return $configured;
        }

        /*
         * Local machines, tests and staging (demo data only) work without
         * one more setting: a key derived from APP_KEY. Production refuses,
         * loudly, rather than quietly tying the two keys together.
         */
        if (app()->environment(['local', 'testing', 'staging'])) {
            return hash_hmac('sha256', 'tastylife-blind-index', (string) config('app.key'), true);
        }

        throw new RuntimeException('BLIND_INDEX_KEY is not set. Generate one with: echo "base64:$(openssl rand -base64 32)" (docs/ops/secrets.md).');
    }

    private static function previousKey(): ?string
    {
        return self::decode(config('privacy.blind_index_previous_key'));
    }

    private static function decode(mixed $key): ?string
    {
        if (! is_string($key) || trim($key) === '') {
            return null;
        }

        $key = trim($key);

        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);

            if ($decoded === false || strlen($decoded) < 32) {
                throw new RuntimeException('BLIND_INDEX_KEY must be "base64:" followed by at least 32 random bytes.');
            }

            return $decoded;
        }

        if (strlen($key) < 32) {
            throw new RuntimeException('BLIND_INDEX_KEY must be at least 32 characters long.');
        }

        return $key;
    }
}
