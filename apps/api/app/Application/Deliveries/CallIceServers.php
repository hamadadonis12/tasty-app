<?php

declare(strict_types=1);

namespace App\Application\Deliveries;

use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Where a phone may connect a call through: our STUN and relay (TURN)
 * server, with a username and password that stop working after a while
 * (docs/ops/in-app-calls.md).
 *
 * coturn's shared-secret scheme ("TURN REST API"): the username is the
 * moment the password expires plus an opaque tag, the password is
 * HMAC-SHA1 of the username with the shared secret. The relay recomputes it,
 * so nothing is stored, and nothing anyone captures is useful for long.
 *
 * The tag is not the account id: the relay's logs say "someone relayed a
 * call", not who.
 */
final class CallIceServers
{
    /**
     * @return array{ice_servers: list<array<string, mixed>>, expires_at: string|null, relay: bool}
     */
    public function for(User $user, ?Carbon $now = null): array
    {
        $now ??= now();
        $turn = (array) config('calls.turn');
        $host = (string) ($turn['host'] ?? '');
        $secret = (string) ($turn['secret'] ?? '');
        $port = (int) ($turn['port'] ?? 3478);
        $tlsPort = (int) ($turn['tls_port'] ?? 0);

        $servers = [];
        /** @var list<string> $stun */
        $stun = (array) config('calls.stun_urls', []);

        if ($host !== '') {
            array_unshift($stun, "stun:{$host}:{$port}");
        }

        if ($stun !== []) {
            $servers[] = ['urls' => array_values(array_unique($stun))];
        }

        if ($host === '' || $secret === '') {
            return ['ice_servers' => $servers, 'expires_at' => null, 'relay' => false];
        }

        $expires = $now->copy()->addSeconds(max(60, (int) ($turn['ttl_seconds'] ?? 5400)));
        $username = $expires->getTimestamp().':'.self::tag($user);

        $urls = ["turn:{$host}:{$port}?transport=udp", "turn:{$host}:{$port}?transport=tcp"];
        if ($tlsPort > 0) {
            $urls[] = "turns:{$host}:{$tlsPort}?transport=tcp";
        }

        $servers[] = [
            'urls' => $urls,
            'username' => $username,
            'credential' => self::password($username, $secret),
        ];

        return ['ice_servers' => $servers, 'expires_at' => $expires->toIso8601String(), 'relay' => true];
    }

    /** What coturn computes for a username: base64 of HMAC-SHA1 with the shared secret. */
    public static function password(string $username, string $secret): string
    {
        return base64_encode(hash_hmac('sha1', $username, $secret, true));
    }

    private static function tag(User $user): string
    {
        return substr(hash_hmac('sha256', 'turn-user:'.$user->getKey(), (string) config('app.key')), 0, 20);
    }
}
