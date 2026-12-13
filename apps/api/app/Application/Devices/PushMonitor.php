<?php

declare(strict_types=1);

namespace App\Application\Devices;

use App\Models\DeviceToken;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What the admin Push health page and the alerts read (owner request,
 * 13 Dec 2026): each push's outcome per phone, the push service's own
 * status, and pushes the API could not hand over at all.
 *
 * - results: one row per phone per push in push_results (no token), kept
 *   push.results.keep_days.
 * - the service's status: the latest status message from push.results
 *   (docs/events/push.status.v1), kept in the cache.
 * - handover failures: a push job that gave up because Kafka (or Firebase,
 *   without Kafka) refused it. Logged as an error, counted, and shown, so a
 *   push service chain that is down is never silent.
 */
final class PushMonitor
{
    private const STATUS_KEY = 'push-service:status';

    private const HANDOVER_LAST_KEY = 'push-handover:last-failure';

    /** Ten-minute buckets of handover failures. */
    private const BUCKET_SECONDS = 600;

    /**
     * Keep one result.
     *
     * @param  array<string, mixed>  $result  shaped like a push.results message
     */
    public function record(array $result): void
    {
        $status = is_string($result['status'] ?? null) ? $result['status'] : 'failed';
        $service = is_string($result['service'] ?? null) ? mb_substr($result['service'], 0, 16) : 'unknown';
        $error = is_string($result['error'] ?? null) ? mb_substr($result['error'], 0, 300) : null;
        $deviceId = is_int($result['device_id'] ?? null) ? $result['device_id'] : null;

        $phone = null;
        if ($deviceId !== null && $service !== 'apns') {
            $phone = DeviceToken::query()->whereKey($deviceId)->first(['id', 'user_id', 'app', 'platform']);
        }

        try {
            DB::table('push_results')->insert([
                'notification_id' => mb_substr((string) ($result['notification_id'] ?? ''), 0, 64),
                'device_id' => $deviceId,
                'user_id' => $phone?->getAttribute('user_id') ?? ($result['user_id'] ?? null),
                'app' => $phone?->getAttribute('app') ?? ($service === 'apns' ? 'customer' : ($result['app'] ?? null)),
                'service' => $service,
                'platform' => $phone?->getAttribute('platform') ?? ($service === 'apns' ? 'ios' : ($result['platform'] ?? null)),
                'status' => mb_substr($status, 0, 16),
                'reason' => PushReasons::of($status, $error),
                'error' => $error,
                'attempts' => min(65535, max(0, (int) ($result['attempts'] ?? 0))),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            // Monitoring must never stop the results reader.
            report($e);
        }
    }

    /**
     * The newest results, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit = 50, ?string $notificationId = null): array
    {
        return DB::table('push_results')
            ->when($notificationId !== null, fn ($q) => $q->where('notification_id', $notificationId))
            ->orderByDesc('id')->limit($limit)->get()
            ->map(fn (object $r): array => [
                'notification_id' => (string) $r->notification_id,
                'app' => $r->app,
                'service' => (string) $r->service,
                'platform' => $r->platform,
                'status' => (string) $r->status,
                'reason' => $r->reason,
                'error' => $r->error,
                'attempts' => (int) $r->attempts,
                'at' => CarbonImmutable::parse($r->created_at)->toIso8601String(),
            ])->all();
    }

    /** Forget results older than push.results.keep_days. Run by push:settle-results. */
    public function prune(): int
    {
        $before = now()->subDays(max(1, (int) config('push.results.keep_days', 7)));

        return DB::table('push_results')->whereIn('id', DB::table('push_results')->where('created_at', '<', $before)->orderBy('id')->limit(10_000)->select('id'))->delete();
    }

    /**
     * The push service said how it is (a status message on push.results).
     *
     * @param  array<string, mixed>  $status
     */
    public function recordStatus(array $status): void
    {
        $providers = is_array($status['providers'] ?? null) ? $status['providers'] : [];
        $known = fn (string $name): array => is_array($providers[$name] ?? null) ? $providers[$name] : [];

        Cache::forever(self::STATUS_KEY, [
            'instance' => mb_substr((string) ($status['instance'] ?? ''), 0, 120),
            'started_at' => is_string($status['started_at'] ?? null) ? $status['started_at'] : null,
            'reported_at' => is_string($status['at'] ?? null) ? $status['at'] : null,
            'received_at' => now()->toIso8601String(),
            'reading' => (bool) ($status['reading'] ?? false),
            'providers' => [
                'fcm' => ['configured' => (bool) ($known('fcm')['configured'] ?? false), 'project_id' => is_string($known('fcm')['project_id'] ?? null) ? mb_substr($known('fcm')['project_id'], 0, 120) : null],
                'hms' => ['configured' => (bool) ($known('hms')['configured'] ?? false)],
                'apns' => ['configured' => (bool) ($known('apns')['configured'] ?? false), 'environment' => ($known('apns')['environment'] ?? null) === 'sandbox' ? 'sandbox' : 'production'],
                'apns_voip' => ['configured' => (bool) ($known('apns_voip')['configured'] ?? false)],
            ],
            'counts' => array_map('intval', array_intersect_key(is_array($status['counts'] ?? null) ? $status['counts'] : [], array_flip(['notifications', 'delivered', 'failed', 'unregistered', 'expired']))),
            'last_notification_at' => is_string($status['last_notification_at'] ?? null) ? $status['last_notification_at'] : null,
            'last_failure' => is_array($status['last_failure'] ?? null) ? [
                'at' => (string) ($status['last_failure']['at'] ?? ''),
                'service' => (string) ($status['last_failure']['service'] ?? ''),
                'error' => mb_substr((string) ($status['last_failure']['error'] ?? ''), 0, 300),
                'reason' => PushReasons::of('failed', (string) ($status['last_failure']['error'] ?? '')),
            ] : null,
        ]);
    }

    /**
     * The latest status from the push service, or null if it never sent one.
     *
     * @return array<string, mixed>|null
     */
    public function serviceStatus(): ?array
    {
        $status = Cache::get(self::STATUS_KEY);

        return is_array($status) ? $status : null;
    }

    /**
     * A push job gave up: nothing was handed over, so no phone gets it. Said
     * loudly (an error in the log, a count the Push health page and the
     * alerts read), never dropped silently.
     *
     * @param  string  $what  the job, e.g. "order update"
     */
    public function handoverFailed(string $what, Throwable $e, ?int $userId = null): void
    {
        $error = mb_substr($e->getMessage(), 0, 300);
        Log::error('A push notification could not be handed over and was not sent. Is Kafka or the push service down?', [
            'what' => $what,
            'user' => $userId,
            'error' => $error,
        ]);

        $bucket = intdiv(now()->getTimestamp(), self::BUCKET_SECONDS);
        $key = "push-handover:failed:{$bucket}";
        Cache::add($key, 0, now()->addDay());
        Cache::increment($key);
        Cache::put(self::HANDOVER_LAST_KEY, ['at' => now()->toIso8601String(), 'what' => $what, 'error' => $error], now()->addDays(7));
    }

    /**
     * Pushes that could not be handed over in the last hour, and the latest.
     *
     * @return array{last_hour: int, last: array{at: string, what: string, error: string}|null}
     */
    public function handoverFailures(): array
    {
        $now = intdiv(now()->getTimestamp(), self::BUCKET_SECONDS);
        $count = 0;
        for ($b = $now - 5; $b <= $now; $b++) {
            $count += (int) Cache::get("push-handover:failed:{$b}", 0);
        }
        $last = Cache::get(self::HANDOVER_LAST_KEY);

        return ['last_hour' => $count, 'last' => is_array($last) ? $last : null];
    }
}
