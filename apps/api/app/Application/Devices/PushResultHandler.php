<?php

declare(strict_types=1);

namespace App\Application\Devices;

use App\Models\DeviceToken;
use App\Models\LiveActivityToken;
use App\Models\MarketingMessage;
use Carbon\CarbonImmutable;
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
 *
 * A token is not forgotten the moment it is reported dead (review F9, PR #50
 * review 2). A wrong Firebase project or key makes every send come back
 * "unregistered", and forgetting at once wiped the user base within a few
 * notifications. So the report only marks the token, and every result is
 * counted per sender and per window (config push.results). settle() judges
 * each finished window:
 *
 *  - the sender still delivered to some phones: the marked tokens really
 *    are dead (even if most of them were, as after a send to an old install
 *    base) and are forgotten;
 *  - nearly nothing was delivered and at least half came back unregistered:
 *    the sender is broken, not the phones. The marks are cleared, every
 *    token is kept, an alert is logged, and the sender stays suspect - no
 *    token of it is forgotten - until a window with normal results;
 *  - too few results to judge: the sender keeps its current standing.
 *
 * A token kept that way is not lost if it really is dead: it is reported
 * again on the next send, and forgotten once the sender is healthy.
 */
final class PushResultHandler
{
    public function __construct(private readonly PushMonitor $monitor = new PushMonitor) {}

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

        $service = is_string($result['service'] ?? null) && $result['service'] !== '' ? mb_substr($result['service'], 0, 16) : 'unknown';

        // Kept a few days for the admin Push health page, with a plain reason.
        $this->monitor->record($result);

        /*
         * An iPhone Live Activity card (service "apns"): device_id is the
         * card's token row, not a phone. A card Apple no longer knows (ended
         * on the phone, app removed) is simply forgotten: it lives for one
         * order, and nothing else is lost with it.
         */
        if ($service === 'apns') {
            if ($status === 'unregistered') {
                LiveActivityToken::whereKey($deviceId)->where('token', $token)->delete();
            }

            return;
        }

        /*
         * An iPhone's call push token (PushKit, service "apns_voip"): device_id
         * is the phone's row. Apple's "gone" is final for that token, which
         * the phone replaces on its next launch; it is forgotten at once,
         * leaving the phone's ordinary push token alone.
         */
        if ($service === 'apns_voip') {
            if ($status === 'unregistered') {
                DeviceToken::whereKey($deviceId)->where('voip_token', $token)->update(['voip_token' => null]);
            }

            return;
        }

        $this->count($service, $status);

        /*
         * A marketing campaign's push reached a phone (close-out: marketing
         * and push): its message counts as delivered. The push's id is the
         * campaign message's id; any other push matches no row.
         */
        $notification = $result['notification_id'] ?? null;
        if ($status === 'delivered' && is_string($notification) && preg_match('/^[0-9a-f-]{36}$/i', $notification) === 1) {
            MarketingMessage::query()->where('public_id', $notification)->whereNull('delivered_at')->update(['delivered_at' => now()]);
        }

        if ($status === 'unregistered') {
            // Marked only; settle() decides once the window has closed.
            DeviceToken::whereKey($deviceId)
                ->where('token', $token)
                ->whereNull('unregistered_at')
                ->update(['unregistered_at' => now(), 'unregistered_service' => $service, 'unregistered_token_hash' => hash('sha256', $token)]);

            return;
        }

        if ($status === 'failed') {
            Log::warning('Push notification could not be delivered.', [
                'device' => $deviceId,
                'service' => $service,
                'error' => $result['error'] ?? null,
                'notification' => $result['notification_id'] ?? null,
            ]);
        }
    }

    /**
     * Judge every finished window that has marked tokens, oldest first, and
     * forget or keep them. Run by `push:settle-results`.
     *
     * @return array{forgotten: int, kept: int}
     */
    public function settle(): array
    {
        // The Push health page's history is kept only a few days.
        $this->monitor->prune();

        $length = self::windowSeconds();
        $current = intdiv(now()->getTimestamp(), $length);
        $forgotten = 0;
        $kept = 0;

        $marked = DeviceToken::query()
            ->whereNotNull('unregistered_at')
            ->where('unregistered_at', '<', CarbonImmutable::createFromTimestamp($current * $length))
            ->orderBy('unregistered_at')
            ->get();

        $groups = $marked->groupBy(fn (DeviceToken $d): string => (string) $d->getAttribute('unregistered_service')
            .'|'.intdiv((int) $d->getAttribute('unregistered_at')?->getTimestamp(), $length));

        foreach ($groups as $key => $devices) {
            [$service, $window] = explode('|', (string) $key);

            if ($this->judge($service, (int) $window) === 'suspect') {
                DeviceToken::whereKey($devices->modelKeys())->update(['unregistered_at' => null, 'unregistered_service' => null, 'unregistered_token_hash' => null]);
                $kept += $devices->count();

                continue;
            }

            foreach ($devices as $device) {
                $clear = ['unregistered_at' => null, 'unregistered_service' => null, 'unregistered_token_hash' => null];

                // The phone registered a new token since: it keeps it.
                if (! hash_equals((string) $device->getAttribute('unregistered_token_hash'), hash('sha256', (string) $device->getAttribute('token')))) {
                    $device->forceFill($clear)->save();

                    continue;
                }

                $device->getAttribute('install_id') === null
                    ? $device->delete()
                    : $device->forceFill(['token' => null, 'push_service' => null] + $clear)->save();
                $forgotten++;
            }
        }

        return ['forgotten' => $forgotten, 'kept' => $kept];
    }

    /** Whether a sender is being treated as broken right now. */
    public static function suspect(string $service): bool
    {
        return Cache::has(self::key($service, 'suspect'));
    }

    /**
     * healthy or suspect, updating the sender's standing. A window with too
     * few results keeps the standing it had, or, with none, is read on its
     * own evidence.
     */
    private function judge(string $service, int $window): string
    {
        $all = (int) Cache::get(self::key($service, 'all', $window), 0);
        $delivered = (int) Cache::get(self::key($service, 'delivered', $window), 0);
        $dead = (int) Cache::get(self::key($service, 'unregistered', $window), 0);

        if ($all < (int) config('push.results.min_results', 20)) {
            if (self::suspect($service)) {
                return 'suspect';
            }

            /*
             * Too few results to judge (tracker NF-154). The latest busy window
             * of the last day decides, if there is one. Otherwise a sender
             * that broke during a quiet spell must still not forget every
             * token reported meanwhile, so the window is read on its own
             * evidence, erring towards keeping tokens: nothing delivered while
             * half or more came back unregistered counts as broken, without
             * raising the alarm on so little. A token kept by mistake is only
             * reported dead again on the next send, and judged then.
             */
            return $this->latestBusyVerdict($service, $window)
                ?? ($delivered === 0 && $dead * 2 >= $all ? 'suspect' : 'healthy');
        }

        $broken = $delivered <= $all * (float) config('push.results.suspect_delivered_share', 0.02) && $dead * 2 >= $all;

        if (! $broken) {
            if (Cache::pull(self::key($service, 'suspect')) !== null) {
                Log::warning('Push results: the sender delivers again; dead tokens are forgotten as before.', ['service' => $service]);
            }

            return 'healthy';
        }

        // Stays suspect until a healthy window clears it; a day without any
        // window to judge lets it lapse.
        Cache::put(self::key($service, 'suspect'), true, now()->addDay());
        Log::critical('Push results: nearly nothing was delivered and most phones were reported unregistered. Tokens are kept; check the push service credentials (wrong Firebase project or key?).', [
            'service' => $service,
            'results' => $all,
            'delivered' => $delivered,
            'unregistered' => $dead,
        ]);

        return 'suspect';
    }

    /** healthy or suspect from the most recent busy window before $window, within the day the counts are kept. */
    private function latestBusyVerdict(string $service, int $window): ?string
    {
        $minimum = (int) config('push.results.min_results', 20);
        $oldest = $window - intdiv(86400, self::windowSeconds());

        for ($earlier = $window - 1; $earlier >= $oldest; $earlier--) {
            $all = (int) Cache::get(self::key($service, 'all', $earlier), 0);

            if ($all < $minimum) {
                continue;
            }

            $delivered = (int) Cache::get(self::key($service, 'delivered', $earlier), 0);
            $dead = (int) Cache::get(self::key($service, 'unregistered', $earlier), 0);

            return $delivered <= $all * (float) config('push.results.suspect_delivered_share', 0.02) && $dead * 2 >= $all ? 'suspect' : 'healthy';
        }

        return null;
    }

    private function count(string $service, string $status): void
    {
        $window = intdiv(now()->getTimestamp(), self::windowSeconds());

        foreach (array_unique(['all', $status]) as $what) {
            $key = self::key($service, $what, $window);
            Cache::add($key, 0, now()->addDay());
            Cache::increment($key);
        }
    }

    private static function windowSeconds(): int
    {
        return max(60, (int) config('push.results.window_seconds', 600));
    }

    private static function key(string $service, string $what, ?int $window = null): string
    {
        return 'push-results:'.$service.($window === null ? '' : ':'.$window).':'.$what;
    }
}
