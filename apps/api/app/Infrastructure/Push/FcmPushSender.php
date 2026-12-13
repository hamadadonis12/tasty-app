<?php

declare(strict_types=1);

namespace App\Infrastructure\Push;

use App\Domain\Providers\PushSender;
use App\Support\Resilience\Resilience;
use App\Support\Resilience\ServiceUnavailable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Push through Firebase Cloud Messaging's HTTP v1 API.
 *
 * Authenticates as a Google service account: a JWT signed with the account's
 * private key is exchanged for an access token, which is cached until shortly
 * before it expires. Configured with FCM_CREDENTIALS, the path to the
 * service-account JSON file downloaded from the Firebase console; the file is
 * a secret and never committed.
 *
 * A token FCM reports as unregistered is returned as such so the caller can
 * delete it. Any other failure throws, so the queued job retries.
 */
final class FcmPushSender implements PushSender
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    /**
     * @param  array{project_id?: string, client_email?: string, private_key?: string, token_uri?: string}  $credentials
     */
    public function __construct(private readonly array $credentials) {}

    public static function fromConfig(): self
    {
        $path = (string) config('services.fcm.credentials');
        $json = $path !== '' && is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;

        return new self(is_array($json) ? $json : []);
    }

    /**
     * Behind the "fcm" circuit breaker, with short timeouts (audit G-96).
     */
    public function send(string $token, string $title, string $body, array $data = []): array
    {
        return app(Resilience::class)->guard('fcm', fn (): array => $this->post($token, $title, $body, $data), Resilience::outage(...));
    }

    /**
     * @param  array<string, string>  $data
     * @return array{delivered: bool, simulated: bool, unregistered: bool, provider: string, reference: ?string}
     */
    private function post(string $token, string $title, string $body, array $data): array
    {
        $response = app(Resilience::class)->http()
            ->withToken($this->accessToken())
            ->acceptJson()
            ->post("https://fcm.googleapis.com/v1/projects/{$this->credentials['project_id']}/messages:send", [
                'message' => $this->message($token, $title, $body, $data),
            ]);

        if ($response->successful()) {
            return [
                'delivered' => true,
                'simulated' => false,
                'unregistered' => false,
                'provider' => $this->name(),
                'reference' => $response->json('name'),
            ];
        }

        if (ServiceUnavailable::isOutage($response)) {
            throw new ServiceUnavailable("FCM is failing (HTTP {$response->status()}).");
        }

        // An error without FCM's own details used to crash here, reading a
        // field of nothing.
        $errorCode = (string) (collect($response->json('error.details') ?? [])
            ->firstWhere('@type', 'type.googleapis.com/google.firebase.fcm.v1.FcmError')['errorCode'] ?? '');

        /*
         * Only FCM's own UNREGISTERED means the token is dead. A bare 404 is
         * what every send gets when the project id is wrong or deleted; it
         * used to be read as a dead token here (the push service was fixed
         * in PR #50 review 2, this copy was not), marking every phone's
         * token for forgetting.
         */
        if ($errorCode === 'UNREGISTERED') {
            return [
                'delivered' => false,
                'simulated' => false,
                'unregistered' => true,
                'provider' => $this->name(),
                'reference' => null,
            ];
        }

        // Apple refused Firebase: the Apple key (.p8) is missing or wrong in
        // Firebase Cloud Messaging. Said in words the Push health page explains.
        if ($errorCode === 'THIRD_PARTY_AUTH_ERROR') {
            throw new RuntimeException("apns_auth_error: Apple refused Firebase; upload the Apple key (.p8) in Firebase Cloud Messaging for this iPhone app (HTTP {$response->status()} {$errorCode}).");
        }
        if ($errorCode === 'SENDER_ID_MISMATCH') {
            throw new RuntimeException("sender_id_mismatch: the phone's app belongs to another Firebase project than FCM_CREDENTIALS (HTTP {$response->status()} {$errorCode}).");
        }

        throw new RuntimeException("FCM refused the notification (HTTP {$response->status()} {$errorCode}).");
    }

    /**
     * The FCM message, shaped as the Push Notification Service shapes it
     * (apps/push-notifications/src/senders/fcm.ts), so a server without that
     * service behaves the same.
     *
     * A delivery offer (RM-47) reaches Android as data only, with its title
     * and body, so the Driver app can build a notification that rings until
     * answered and opens full screen; iPhones get a time-sensitive alert.
     * Both expire with the offer.
     *
     * @param  array<string, string>  $data
     * @return array<string, mixed>
     */
    private function message(string $token, string $title, string $body, array $data): array
    {
        // FCM data values must be strings.
        $data = array_map('strval', $data);

        $type = $data['type'] ?? null;

        // An in-app call (docs/ops/in-app-calls.md), as the push service
        // sends it: see apps/push-notifications/src/senders/fcm.ts.
        if ($type === 'call.incoming' || $type === 'call.ended') {
            return self::callMessage($token, $title, $body, $data);
        }

        if ($type !== 'offer.created') {
            return [
                'token' => $token,
                'notification' => ['title' => $title, 'body' => $body],
                'data' => $data,
                'android' => ['priority' => 'high', 'notification' => ['sound' => 'default']],
                'apns' => ['headers' => ['apns-priority' => '10'], 'payload' => ['aps' => ['sound' => 'default']]],
            ];
        }

        // Sent the moment the offer is made, so the offer's whole lifetime.
        $ttl = max(1, (int) config('dispatch.offer_ttl_seconds'));

        return [
            'token' => $token,
            'data' => $data + ['title' => $title, 'body' => $body, 'ttl_seconds' => (string) $ttl],
            'android' => ['priority' => 'high', 'ttl' => "{$ttl}s"],
            'apns' => [
                'headers' => [
                    'apns-priority' => '10',
                    'apns-push-type' => 'alert',
                    'apns-expiration' => (string) (time() + $ttl),
                ],
                'payload' => ['aps' => [
                    'alert' => ['title' => $title, 'body' => $body],
                    'sound' => 'default',
                    'interruption-level' => 'time-sensitive',
                ]],
            ],
        ];
    }

    /**
     * A call ringing: data only at high priority on Android, so the app shows
     * its full-screen incoming call; an alert on an iPhone without a call
     * push token. A call that stopped ringing: silent, to take that screen
     * down.
     *
     * @param  array<string, string>  $data
     * @return array<string, mixed>
     */
    private static function callMessage(string $token, string $title, string $body, array $data): array
    {
        $ttl = max(1, (int) config('calls.ring_seconds', 45));

        if ($data['type'] === 'call.ended') {
            return [
                'token' => $token,
                'data' => $data,
                'android' => ['priority' => 'high', 'ttl' => "{$ttl}s"],
                'apns' => [
                    'headers' => ['apns-priority' => '5', 'apns-push-type' => 'background'],
                    'payload' => ['aps' => ['content-available' => 1]],
                ],
            ];
        }

        return [
            'token' => $token,
            'data' => $data + ['title' => $title, 'body' => $body, 'ttl_seconds' => (string) $ttl],
            'android' => ['priority' => 'high', 'ttl' => "{$ttl}s"],
            'apns' => [
                'headers' => [
                    'apns-priority' => '10',
                    'apns-push-type' => 'alert',
                    'apns-expiration' => (string) (time() + $ttl),
                ],
                'payload' => ['aps' => [
                    'alert' => ['title' => $title, 'body' => $body],
                    'sound' => 'default',
                    'interruption-level' => 'time-sensitive',
                ]],
            ],
        ];
    }

    public function isConfigured(): bool
    {
        return isset($this->credentials['project_id'], $this->credentials['client_email'], $this->credentials['private_key']);
    }

    public function name(): string
    {
        return 'fcm';
    }

    private function accessToken(): string
    {
        return Cache::remember('fcm.access_token.'.md5($this->credentials['client_email']), 3000, function (): string {
            $tokenUri = $this->credentials['token_uri'] ?? 'https://oauth2.googleapis.com/token';

            $response = app(Resilience::class)->http()->asForm()->post($tokenUri, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $this->signedAssertion($tokenUri),
            ]);

            if (ServiceUnavailable::isOutage($response)) {
                throw new ServiceUnavailable("Google's token service is failing (HTTP {$response->status()}).");
            }

            if (! $response->successful() || ! is_string($response->json('access_token'))) {
                throw new RuntimeException("Google refused the FCM service account (HTTP {$response->status()}).");
            }

            return $response->json('access_token');
        });
    }

    private function signedAssertion(string $audience): string
    {
        $now = time();
        $encode = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

        $unsigned = $encode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']))
            .'.'.$encode((string) json_encode([
                'iss' => $this->credentials['client_email'],
                'scope' => self::SCOPE,
                'aud' => $audience,
                'iat' => $now,
                'exp' => $now + 3600,
            ]));

        $key = openssl_pkey_get_private($this->credentials['private_key']);

        if ($key === false || ! openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('The FCM service account private key could not be used.');
        }

        return $unsigned.'.'.$encode($signature);
    }
}
