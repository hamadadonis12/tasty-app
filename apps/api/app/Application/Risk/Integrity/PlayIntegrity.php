<?php

declare(strict_types=1);

namespace App\Application\Risk\Integrity;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Google Play Integrity, checked on the server (enterprise gaps B4).
 *
 * The Android app asks Play for a token with our challenge in it and sends
 * the token here. We ask Google to decode it (decodeIntegrityToken, with the
 * service account in config/integrity.php) and check what it says:
 *
 * - it was made for our app's package, with the challenge we issued, in the
 *   last few minutes;
 * - the app is the one from the Play Store (PLAY_RECOGNIZED);
 * - the phone meets the integrity level we ask for (MEETS_DEVICE_INTEGRITY
 *   by default).
 *
 * Google being unreachable is reported as such ("provider_unavailable"),
 * which the risk rules treat as no check rather than a failed one.
 */
final class PlayIntegrity
{
    public const METHOD = 'play_integrity';

    public function configured(): bool
    {
        return $this->serviceAccount() !== null;
    }

    public function verify(string $token, string $app, string $challenge): IntegrityVerdict
    {
        $package = (string) config("integrity.play.packages.{$app}");

        try {
            $response = Http::withToken($this->accessToken())
                ->timeout((int) config('integrity.play.timeout_seconds', 8))
                ->acceptJson()
                ->post(sprintf((string) config('integrity.play.decode_url'), $package), ['integrity_token' => $token]);
        } catch (Throwable $e) {
            report($e);

            return IntegrityVerdict::fail(self::METHOD, 'provider_unavailable');
        }

        if ($response->status() === 400) {
            return IntegrityVerdict::fail(self::METHOD, 'token_invalid');
        }

        if (! $response->successful()) {
            return IntegrityVerdict::fail(self::METHOD, 'provider_unavailable');
        }

        return self::judge((array) $response->json('tokenPayloadExternal'), $package, $challenge);
    }

    /**
     * What a decoded token says, against what we expect.
     *
     * @param  array<string, mixed>  $payload  tokenPayloadExternal
     */
    public static function judge(array $payload, string $package, string $challenge): IntegrityVerdict
    {
        $reasons = [];
        $request = (array) ($payload['requestDetails'] ?? []);

        if (($request['requestPackageName'] ?? null) !== $package) {
            $reasons[] = 'wrong_package';
        }

        // Google returns the challenge as it was sent; padding may differ.
        if (rtrim((string) ($request['nonce'] ?? ''), '=') !== rtrim($challenge, '=')) {
            $reasons[] = 'nonce_mismatch';
        }

        $madeAt = (int) ($request['timestampMillis'] ?? 0) / 1000;
        if ($madeAt < now()->subSeconds((int) config('integrity.challenge_seconds', 300))->getTimestamp() || $madeAt > now()->addMinute()->getTimestamp()) {
            $reasons[] = 'stale';
        }

        $appVerdict = (array) ($payload['appIntegrity'] ?? []);
        if ((bool) config('integrity.play.require_play_recognized', true) && ($appVerdict['appRecognitionVerdict'] ?? null) !== 'PLAY_RECOGNIZED') {
            $reasons[] = 'app_not_recognized';
        }

        $device = (array) (($payload['deviceIntegrity'] ?? [])['deviceRecognitionVerdict'] ?? []);
        $needed = (string) config('integrity.play.device_verdict', 'MEETS_DEVICE_INTEGRITY');
        // A stronger verdict includes the weaker ones.
        $levels = ['MEETS_BASIC_INTEGRITY', 'MEETS_DEVICE_INTEGRITY', 'MEETS_STRONG_INTEGRITY'];
        $enough = array_slice($levels, max(0, (int) array_search($needed, $levels, true)));
        if (array_intersect($enough, $device) === []) {
            $reasons[] = 'device_integrity';
        }

        return $reasons === [] ? IntegrityVerdict::pass(self::METHOD) : IntegrityVerdict::fail(self::METHOD, ...$reasons);
    }

    /** An OAuth token for the service account, kept until shortly before it ends. */
    private function accessToken(): string
    {
        $account = $this->serviceAccount() ?? throw new RuntimeException('Play Integrity is not configured.');

        return Cache::remember('play-integrity:access-token:'.hash('sha256', $account['client_email']), now()->addMinutes(50), function () use ($account): string {
            $now = time();
            $tokenUrl = (string) ($account['token_uri'] ?? config('integrity.play.token_url'));

            $assertion = Jwt::sign(['alg' => 'RS256', 'typ' => 'JWT'], [
                'iss' => $account['client_email'],
                'scope' => 'https://www.googleapis.com/auth/playintegrity',
                'aud' => $tokenUrl,
                'iat' => $now,
                'exp' => $now + 3600,
            ], $account['private_key']);

            $response = Http::asForm()->timeout((int) config('integrity.play.timeout_seconds', 8))->post($tokenUrl, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $assertion,
            ]);

            $token = $response->json('access_token');

            if (! $response->successful() || ! is_string($token)) {
                throw new RuntimeException('Google refused the Play Integrity service account ('.$response->status().').');
            }

            return $token;
        });
    }

    /** @return array{client_email: string, private_key: string, token_uri?: string}|null */
    private function serviceAccount(): ?array
    {
        $value = config('integrity.play.service_account');

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $json = str_starts_with(ltrim($value), '{') ? $value : (is_readable($value) ? (string) file_get_contents($value) : '');
        $account = json_decode($json, true);

        return is_array($account) && is_string($account['client_email'] ?? null) && is_string($account['private_key'] ?? null)
            ? $account
            : null;
    }
}
