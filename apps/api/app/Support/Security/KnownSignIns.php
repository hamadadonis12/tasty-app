<?php

declare(strict_types=1);

namespace App\Support\Security;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Where a person has signed in from successfully (review L3, PR #60 review).
 *
 * The per-account limits that slow guessing down must not also keep the real
 * person out. Three things are remembered for thirty days after a successful
 * sign-in, from strongest to weakest:
 *
 *  - the device: the app's own install id (the driver and customer apps send
 *    it), or the portal's browser id. Random, never shown to anyone else, so
 *    a stranger cannot claim it;
 *  - the exact address. Under carrier NAT in Kinshasa many subscribers share
 *    one public address, and it changes often, so on its own it protects
 *    little and may be a stranger's too;
 *  - the address's network (a /24, or a /48 for IPv6): the person's usual
 *    carrier pool after their address changed - and everyone else's on it.
 *
 * Callers decide how far each one is trusted; see LoginLimits.
 */
final class KnownSignIns
{
    private const DAYS = 30;

    public static function remember(string $subject, ?string $ip, ?string $device = null): void
    {
        $until = now()->addDays(self::DAYS);

        if ($device !== null && $device !== '') {
            Cache::put(self::key('known-device:', $subject, $device), true, $until);
        }

        if ($ip !== null && $ip !== '') {
            Cache::put(self::key('known-address:', $subject, $ip), true, $until);
            Cache::put(self::key('known-network:', $subject, self::network($ip)), true, $until);
        }
    }

    public static function recognise(string $subject, ?string $ip, ?string $device = null): Recognition
    {
        return match (true) {
            $device !== null && $device !== '' && Cache::has(self::key('known-device:', $subject, $device)) => Recognition::Device,
            $ip === null || $ip === '' => Recognition::Stranger,
            Cache::has(self::key('known-address:', $subject, $ip)) => Recognition::Address,
            Cache::has(self::key('known-network:', $subject, self::network($ip))) => Recognition::Network,
            default => Recognition::Stranger,
        };
    }

    /**
     * The device a request says it comes from: the install id of the
     * device block the apps and portals send, once validated
     * (DeviceRegistry::rules()). Null when there is none.
     */
    public static function deviceOf(Request $request): ?string
    {
        $id = $request->input('device.install_id');

        return is_string($id) && preg_match('/^[A-Za-z0-9_-]{8,64}$/', $id) === 1 ? $id : null;
    }

    /** The /24 (IPv4) or /48 (IPv6) an address belongs to. */
    public static function network(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return implode('.', array_slice(explode('.', $ip), 0, 3)).'.0/24';
        }

        $packed = @inet_pton($ip);

        return $packed === false ? $ip : bin2hex(substr($packed, 0, 6)).'::/48';
    }

    /** Hashed, so the cache holds no address or install id in the clear. */
    private static function key(string $kind, string $subject, string $value): string
    {
        // The address key is written as it was before devices and networks
        // were remembered, so addresses already known stay known.
        return $kind.hash('sha256', $subject.'|'.$value);
    }
}
