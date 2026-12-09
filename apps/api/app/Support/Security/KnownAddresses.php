<?php

declare(strict_types=1);

namespace App\Support\Security;

use Illuminate\Support\Facades\Cache;

/**
 * Network addresses a person has signed in from successfully (review L3).
 *
 * The per-account limits that slow guessing down must not also keep the real
 * person out. Someone who signed in from this address in the last thirty days
 * is let past those account-wide limits; the per-address limits still apply
 * to them, so a shared address does not become a free pass for guessing.
 */
final class KnownAddresses
{
    private const DAYS = 30;

    public static function remember(string $subject, ?string $ip): void
    {
        if ($ip !== null && $ip !== '') {
            Cache::put(self::key($subject, $ip), true, now()->addDays(self::DAYS));
        }
    }

    public static function knows(string $subject, ?string $ip): bool
    {
        return $ip !== null && $ip !== '' && Cache::has(self::key($subject, $ip));
    }

    private static function key(string $subject, string $ip): string
    {
        return 'known-address:'.hash('sha256', $subject.'|'.$ip);
    }
}
