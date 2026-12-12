<?php

declare(strict_types=1);

namespace App\Application\Risk\Integrity;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Apple DeviceCheck, for iPhones that cannot use App Attest (enterprise gaps
 * B4). The app sends a token from DCDevice; we ask Apple whether it came
 * from a genuine Apple device running our app (validate_device_token). It
 * says less than App Attest - nothing about whether the app was changed - so
 * App Attest is used whenever the phone supports it.
 */
final class DeviceCheck
{
    public const METHOD = 'device_check';

    public function configured(): bool
    {
        return $this->key() !== null && is_string(config('integrity.apple.team_id')) && config('integrity.apple.team_id') !== '';
    }

    public function verify(string $token): IntegrityVerdict
    {
        $key = $this->key();

        if ($key === null) {
            return IntegrityVerdict::fail(self::METHOD, 'not_configured');
        }

        $host = (bool) config('integrity.apple.device_check.development')
            ? 'https://api.development.devicecheck.apple.com'
            : 'https://api.devicecheck.apple.com';

        try {
            $jwt = Jwt::sign(
                ['alg' => 'ES256', 'kid' => (string) config('integrity.apple.device_check.key_id')],
                ['iss' => (string) config('integrity.apple.team_id'), 'iat' => time()],
                $key,
            );

            $response = Http::withToken($jwt)
                ->timeout((int) config('integrity.apple.device_check.timeout_seconds', 8))
                ->post($host.'/v1/validate_device_token', [
                    'device_token' => $token,
                    'transaction_id' => (string) Str::uuid(),
                    'timestamp' => (int) floor(microtime(true) * 1000),
                ]);
        } catch (Throwable $e) {
            report($e);

            return IntegrityVerdict::fail(self::METHOD, 'provider_unavailable');
        }

        return match (true) {
            $response->successful() => IntegrityVerdict::pass(self::METHOD),
            $response->status() === 400 => IntegrityVerdict::fail(self::METHOD, 'token_invalid'),
            default => IntegrityVerdict::fail(self::METHOD, 'provider_unavailable'),
        };
    }

    private function key(): ?string
    {
        $value = config('integrity.apple.device_check.private_key');
        $id = config('integrity.apple.device_check.key_id');

        if (! is_string($value) || trim($value) === '' || ! is_string($id) || $id === '') {
            return null;
        }

        $pem = str_contains($value, 'BEGIN PRIVATE KEY') ? $value : (is_readable($value) ? (string) file_get_contents($value) : '');

        return $pem === '' ? null : str_replace('\n', "\n", $pem);
    }
}
