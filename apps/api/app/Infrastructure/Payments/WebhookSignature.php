<?php

declare(strict_types=1);

namespace App\Infrastructure\Payments;

/**
 * HMAC-SHA256 callback signatures: `t=<unix time>,v1=<hex>` over "t.body".
 *
 * Including the time in what is signed, and refusing old timestamps, is what
 * stops a captured callback from being replayed later. The comparison is
 * constant-time.
 */
final class WebhookSignature
{
    public static function sign(string $body, string $secret, ?int $timestamp = null): string
    {
        $timestamp ??= time();

        return "t={$timestamp},v1=".hash_hmac('sha256', "{$timestamp}.{$body}", $secret);
    }

    public static function verify(string $body, ?string $header, string $secret, int $toleranceSeconds): bool
    {
        if ($header === null || $secret === '') {
            return false;
        }

        $parts = [];
        foreach (explode(',', $header) as $pair) {
            [$key, $value] = array_pad(explode('=', trim($pair), 2), 2, '');
            $parts[$key] = $value;
        }

        $timestamp = (int) ($parts['t'] ?? 0);
        $signature = $parts['v1'] ?? '';

        if ($timestamp === 0 || abs(time() - $timestamp) > $toleranceSeconds) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', "{$timestamp}.{$body}", $secret), $signature);
    }
}
