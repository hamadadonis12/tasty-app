<?php

declare(strict_types=1);

namespace App\Support\Security;

use Illuminate\Support\Facades\RateLimiter;

/**
 * The per-account limits on password sign-in (audit G-144, reviews L3, PR #53
 * finding 1, PR #60 findings 1 and 2, tracker NF-150).
 *
 * The route's own limits (5 a minute per account and address, 20 a minute per
 * address) apply to everyone. These bound guessing at one account from many
 * addresses, without letting a stranger spend them and lock the real person
 * out. How much applies depends on what KnownSignIns recognises:
 *
 *  - a device this account signed in on: nothing more. Nobody else can name
 *    it, so strangers' failures never keep the person out (NF-150);
 *  - the exact address it signed in from: 30 tries an hour, counted for that
 *    address alone, so strangers elsewhere on the network cannot use them up;
 *  - the network (/24, /48) of such an address, or nothing at all: 30 tries
 *    an hour per network. Carrier NAT puts strangers on the same network, so
 *    this is shared with them;
 *  - and for a stranger also a progressive delay (20 tries an hour free, then
 *    each waits a little longer, up to a minute) and a ceiling of 50 an hour
 *    per account, whatever the network.
 *
 * Only tries that are let through count towards the per-network limit and the
 * ceiling (PR #60 finding 1). Counting the ones the delay turned away let a
 * dozen addresses spend the ceiling in a minute and lock the account against
 * every new address for the hour, the right password included; now the
 * ceiling takes most of an hour of tries to reach, each of which is one
 * guess actually checked.
 *
 * Everything is claimed before the password is checked, atomically, so
 * parallel tries cannot all go through on one slot.
 */
final class LoginLimits
{
    /** Tries per hour per account and network, or per account and known address. */
    public const PER_NETWORK_PER_HOUR = 30;

    /** Tries per hour per account from strangers before the wait starts. */
    public const FREE_PER_HOUR = 20;

    /** The hard ceiling per account per hour for strangers. */
    public const STRANGERS_PER_HOUR = 50;

    private const HOUR = 3600;

    /**
     * Claim one sign-in attempt.
     *
     * @param  string  $subject  the account ("user:<id>"), or for an unknown
     *                           account the identifier, keyed the same way so
     *                           neither says who has one
     * @return int 0 when it may go ahead (and is counted), otherwise about how
     *             many seconds to wait
     */
    public static function claim(string $subject, ?string $ip, ?string $device): int
    {
        $ip = (string) $ip;
        $recognised = KnownSignIns::recognise($subject, $ip, $device);

        if ($recognised === Recognition::Device) {
            return 0;
        }

        $network = 'login-network:'.$subject.'|'.($recognised === Recognition::Address ? $ip : KnownSignIns::network($ip));

        if ($recognised !== Recognition::Stranger) {
            return self::take($network, self::PER_NETWORK_PER_HOUR);
        }

        $ceiling = 'login-account:'.$subject;

        foreach ([$network => self::PER_NETWORK_PER_HOUR, $ceiling => self::STRANGERS_PER_HOUR] as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return max(1, RateLimiter::availableIn($key));
            }
        }

        $wait = (new ProgressiveDelay('login-failures:'.$subject, self::FREE_PER_HOUR, self::HOUR, baseSeconds: 2, maxSeconds: 60))->attempt();

        if ($wait > 0) {
            return $wait;
        }

        // Let through: now it counts. Parallel tries that passed the checks
        // above together are held to the limits here.
        return self::take($network, self::PER_NETWORK_PER_HOUR) ?: self::take($ceiling, self::STRANGERS_PER_HOUR);
    }

    /** Count one try against a limit; the wait if that went past it, else 0. */
    private static function take(string $key, int $max): int
    {
        return RateLimiter::hit($key, self::HOUR) > $max ? max(1, RateLimiter::availableIn($key)) : 0;
    }
}
