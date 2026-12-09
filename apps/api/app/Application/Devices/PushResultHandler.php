<?php

declare(strict_types=1);

namespace App\Application\Devices;

use App\Models\DeviceToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Acts on what happened to a push on one phone.
 *
 * A dead token (app removed, token replaced) is forgotten, so it is not sent
 * to again. The phone itself stays on record: it still signed in, and it may
 * register a new token later. Only a row the token itself identified (from
 * older app versions, without an install id) is removed.
 *
 * Safe to run twice for the same result, as Kafka may deliver it again: the
 * token must still match, so a phone that has since registered a new token
 * keeps it.
 */
final class PushResultHandler
{
    /**
     * @param  array<string, mixed>  $result  one message from push.results
     */
    public function handle(array $result): void
    {
        $deviceId = $result['device_id'] ?? null;
        $token = $result['token'] ?? null;
        $status = $result['status'] ?? null;

        if (! is_int($deviceId) || ! is_string($token) || $token === '' || ! is_string($status)) {
            Log::warning('Push result ignored: not in the expected shape.');

            return;
        }

        $service = is_string($result['service'] ?? null) ? $result['service'] : 'unknown';
        $this->count($service, $status);

        if ($status === 'unregistered') {
            /*
             * A wrong Firebase project or key makes every send come back
             * "unregistered", and the whole user base lost its tokens within
             * a few notifications (review F9). When most of a sender's recent
             * results say so, it is the sender that is broken, not the
             * phones: stop forgetting tokens and say so loudly.
             */
            if ($this->breakerOpen($service)) {
                return;
            }

            $device = DeviceToken::whereKey($deviceId)->where('token', $token)->first();

            if ($device === null) {
                return;
            }

            $device->getAttribute('install_id') === null
                ? $device->delete()
                : $device->forceFill(['token' => null, 'push_service' => null])->save();

            return;
        }

        if ($status === 'failed') {
            Log::warning('Push notification could not be delivered.', [
                'device' => $deviceId,
                'service' => $result['service'] ?? null,
                'error' => $result['error'] ?? null,
                'notification' => $result['notification_id'] ?? null,
            ]);
        }
    }

    /** Window length for the breaker, in seconds. */
    private const WINDOW_SECONDS = 600;

    private function windowKey(string $service, string $what): string
    {
        return 'push-results:'.$service.':'.intdiv(time(), self::WINDOW_SECONDS).':'.$what;
    }

    private function count(string $service, string $status): void
    {
        foreach (['all', $status === 'unregistered' ? 'unregistered' : null] as $what) {
            if ($what === null) {
                continue;
            }
            $key = $this->windowKey($service, $what);
            Cache::add($key, 0, self::WINDOW_SECONDS * 2);
            Cache::increment($key);
        }
    }

    /**
     * Whether too many of this sender's results in the current window are
     * "unregistered" to believe them (push.results.breaker_*).
     */
    private function breakerOpen(string $service): bool
    {
        $all = (int) Cache::get($this->windowKey($service, 'all'), 0);
        $dead = (int) Cache::get($this->windowKey($service, 'unregistered'), 0);
        $minimum = (int) config('push.results.breaker_min_results', 20);
        $share = (float) config('push.results.breaker_unregistered_share', 0.5);

        if ($all < $minimum || $dead < $all * $share) {
            return false;
        }

        // Once per window, not once per result.
        if (Cache::add($this->windowKey($service, 'alerted'), true, self::WINDOW_SECONDS * 2)) {
            Log::critical('Push results: most recent sends say the phone is unregistered. Tokens are kept; check the push service credentials (wrong Firebase project or key?).', [
                'service' => $service,
                'results' => $all,
                'unregistered' => $dead,
            ]);
        }

        return true;
    }
}
