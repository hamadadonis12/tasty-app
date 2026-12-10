<?php

declare(strict_types=1);

namespace App\Support\Security;

/**
 * Network addresses and ranges ("CIDR"), written one way.
 *
 * "203.0.113.7" is 203.0.113.7/32; "203.0.113.77/24" is 203.0.113.0/24;
 * IPv6 likewise, in its shortest form. Used by the admin console's address
 * check (docs/ops/admin-vpn.md), so that one range is always stored and
 * compared the same way, however it was typed.
 */
final class NetworkRange
{
    /** The range in its usual form, or null when it is not an address or range. */
    public static function normalise(string $input): ?string
    {
        $input = trim($input);

        if ($input === '' || preg_match('/\s/', $input) === 1) {
            return null;
        }

        [$address, $prefix] = str_contains($input, '/') ? explode('/', $input, 2) : [$input, null];

        $binary = @inet_pton(trim($address, '[]'));

        if ($binary === false || $binary === '') {
            return null;
        }

        $bits = strlen($binary) * 8;

        if ($prefix === null) {
            $length = $bits;
        } elseif (preg_match('/^\d{1,3}$/', $prefix) === 1 && (int) $prefix <= $bits) {
            $length = (int) $prefix;
        } else {
            return null;
        }

        $network = inet_ntop(self::mask($binary, $length));

        return $network === false ? null : $network.'/'.$length;
    }

    /** 4 or 6. */
    public static function family(string $range): int
    {
        return str_contains($range, ':') ? 6 : 4;
    }

    public static function prefix(string $range): int
    {
        return (int) explode('/', $range, 2)[1];
    }

    /** Whether `$outer` holds every address of `$inner`. */
    public static function covers(string $outer, string $inner): bool
    {
        $outer = self::normalise($outer);
        $inner = self::normalise($inner);

        if ($outer === null || $inner === null || self::family($outer) !== self::family($inner)) {
            return false;
        }

        $length = self::prefix($outer);

        if ($length > self::prefix($inner)) {
            return false;
        }

        $innerNetwork = (string) inet_pton(explode('/', $inner)[0]);
        $outerNetwork = (string) inet_pton(explode('/', $outer)[0]);

        return self::mask($innerNetwork, $length) === $outerNetwork;
    }

    /** Whether the address is in the range. */
    public static function contains(string $range, string $address): bool
    {
        $address = self::address($address);

        return $address !== null && self::covers($range, $address);
    }

    /**
     * One address, written the usual way, or null when it is not one. An
     * IPv4 address carried as IPv6 ("::ffff:203.0.113.7", as a server
     * listening on both may report it) is the IPv4 address.
     */
    public static function address(string $address): ?string
    {
        $address = trim($address, " \t[]");

        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        if (preg_match('/^::ffff:(\d{1,3}(\.\d{1,3}){3})$/i', $address, $m) === 1) {
            return $m[1];
        }

        $binary = inet_pton($address);

        return $binary === false ? null : (inet_ntop($binary) ?: null);
    }

    /**
     * A setting such as "41.243.12.0/24 10.8.0.0/16" or "a, b": the ranges in
     * it, written the usual way. Anything that is not a range is left out.
     *
     * @return list<string>
     */
    public static function parseList(string $setting): array
    {
        $ranges = [];

        foreach (preg_split('/[\s,]+/', trim($setting)) ?: [] as $part) {
            $range = self::normalise($part);

            if ($range !== null) {
                $ranges[] = $range;
            }
        }

        return array_values(array_unique($ranges));
    }

    private static function mask(string $binary, int $length): string
    {
        $out = '';

        foreach (str_split($binary) as $i => $byte) {
            $keep = max(0, min(8, $length - $i * 8));
            $out .= chr(ord($byte) & ((0xFF << (8 - $keep)) & 0xFF));
        }

        return $out;
    }
}
