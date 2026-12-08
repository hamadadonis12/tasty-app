<?php

declare(strict_types=1);

namespace App\Application\Partners;

use App\Domain\Providers\HostResolver;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;

/**
 * Keeps partner webhooks off our own network (tracker G-126).
 *
 * A webhook URL is chosen by someone outside TastyLife, and the server then
 * calls it. Without care that is a way to make the API call its own admin
 * ports, the cloud metadata service or anything else on the private network
 * (server-side request forgery). So:
 *
 * - https only, no user name or password in the URL, no "localhost" names;
 * - the name is resolved, and every address it resolves to must be public:
 *   no private, loopback, link-local (169.254/16, the metadata service),
 *   carrier-grade NAT, multicast, reserved or IPv6 unique-local ranges, and
 *   no IPv4 hidden inside an IPv6 address;
 * - the request then goes to the checked address itself (resolve, then
 *   connect), so a name that changes its answer between the check and the
 *   call (DNS rebinding) cannot slip through;
 * - redirects are not followed.
 */
final class WebhookUrlGuard
{
    /** CIDR ranges no webhook may reach. */
    private const BLOCKED = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
        '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16',
        '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        '255.255.255.255/32',
        // IPv6: unspecified and loopback; IPv4-compatible (::a.b.c.d),
        // IPv4-mapped and IPv4-translated; NAT64 well-known and local-use
        // (RFC 8215); discard; Teredo and 6to4, which carry an IPv4 address;
        // documentation; unique-local, site-local, link-local; multicast.
        '::/96', '::1/128', '::ffff:0:0/96', '::ffff:0:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48',
        '100::/64', '2001::/32', '2001:db8::/32', '2002::/16',
        'fc00::/7', 'fec0::/10', 'fe80::/10', 'ff00::/8',
    ];

    public function __construct(private readonly HostResolver $resolver) {}

    /**
     * Checks a URL as typed, before it is saved. Resolves it too, so an
     * administrator learns at once that it points somewhere it may not.
     */
    public function assertAcceptable(string $url): void
    {
        $this->target($url);
    }

    /**
     * Where to connect for this URL: its host, port and one checked address.
     *
     * @return array{host: string, port: int, ip: string}
     */
    public function target(string $url): array
    {
        $parts = parse_url($url);

        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])) {
            throw self::refuse(__('A webhook address must start with https://.'));
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw self::refuse(__('A webhook address may not contain a user name or password.'));
        }

        $host = strtolower(trim((string) $parts['host'], '[]'));
        $port = (int) ($parts['port'] ?? 443);

        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw self::refuse(__('A webhook address must be on the public internet.'));
        }

        $addresses = $this->resolver->resolve($host);

        if ($addresses === []) {
            throw self::refuse(__('The webhook address could not be found. Check the host name.'));
        }

        foreach ($addresses as $ip) {
            if (! self::isPublic($ip)) {
                throw self::refuse(__('A webhook address must be on the public internet.'));
            }
        }

        return ['host' => $host, 'port' => $port, 'ip' => $addresses[0]];
    }

    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if ((bool) config('partners.webhooks.allow_private_addresses', false) && app()->environment('local')) {
            return true;
        }

        foreach (self::BLOCKED as $range) {
            if (self::inRange($ip, $range)) {
                return false;
            }
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private static function inRange(string $ip, string $cidr): bool
    {
        [$subnet, $bits] = explode('/', $cidr);
        $address = inet_pton($ip);
        $network = inet_pton($subnet);

        if ($address === false || $network === false || strlen($address) !== strlen($network)) {
            return false;
        }

        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);

        if (substr($address, 0, $bytes) !== substr($network, 0, $bytes)) {
            return false;
        }

        $rest = $bits % 8;

        if ($rest === 0) {
            return true;
        }

        $mask = 0xFF << (8 - $rest) & 0xFF;

        return (ord($address[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
    }

    private static function refuse(string $message): DomainException
    {
        return DomainException::of(ErrorCode::ValidationFailed, ['url' => [$message]]);
    }
}
