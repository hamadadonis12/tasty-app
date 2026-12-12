<?php

declare(strict_types=1);

namespace App\Application\Risk\Integrity;

use Illuminate\Support\Facades\Cache;

/**
 * One-time challenges for the integrity checks (enterprise gaps B4).
 *
 * The app asks for one, has Google or Apple sign it into their answer, and
 * sends the answer back; the challenge then cannot be used again. That stops
 * a good answer recorded on a genuine phone being replayed from another.
 * Each challenge belongs to one phone (install id) and app, and lasts
 * config('integrity.challenge_seconds').
 */
final class IntegrityChallenges
{
    public function issue(string $installId, string $app): string
    {
        $challenge = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        Cache::put(self::key($challenge), $installId.'|'.$app, now()->addSeconds((int) config('integrity.challenge_seconds', 300)));

        return $challenge;
    }

    /** Whether the challenge was issued to this phone and app; it is used up either way. */
    public function consume(string $challenge, string $installId, string $app): bool
    {
        return Cache::pull(self::key($challenge)) === $installId.'|'.$app;
    }

    private static function key(string $challenge): string
    {
        return 'integrity-challenge:'.hash('sha256', $challenge);
    }
}
