<?php

declare(strict_types=1);

namespace App\Application\Devices;

use App\Application\Features\FeatureFlags;
use App\Application\Notifications\CampaignPushChannel;
use App\Domain\Providers\PushSender;
use App\Models\OutboxMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Everything the admin Push health page shows, and the problems the alerts
 * raise (owner request, 13 Dec 2026). No secret is ever returned: only
 * whether each provider is set up, the Firebase project id and counts.
 *
 * Problems, as short codes the console words in English and French:
 *  - push_service_off      Kafka is not set up, so the push service is not used;
 *                          the API sends Firebase pushes itself (or cannot)
 *  - api_fcm_missing       ...and FCM_CREDENTIALS is not set on the API either
 *  - service_never_heard   Kafka is set up but the push service never reported
 *  - service_silent        no word from the push service for a while
 *  - service_not_reading   the push service says it is not reading
 *  - fcm_missing           the push service has no Firebase key
 *  - apple_key_missing     recent pushes failed because Apple refused Firebase
 *  - handover_failing      pushes could not be handed over in the last hour
 *  - outbox_backlog        campaign pushes waiting to reach Kafka
 *  - no_tokens             no phone has a push token at all
 *  - switched_off          the "push-notifications" switch in Features is off
 *                          (or on for only some people): order pushes are not queued
 */
final class PushHealth
{
    public function __construct(
        private readonly PushMonitor $monitor,
        private readonly PushSender $apiSender,
        private readonly FeatureFlags $flags,
    ) {}

    /** @return array<string, mixed> */
    public function report(): array
    {
        $kafka = (array) config('services.kafka.brokers', []) !== [];
        $status = $this->monitor->serviceStatus();
        $silentAfter = max(60, (int) config('push.status.silent_after_seconds', 300));
        $received = isset($status['received_at']) ? CarbonImmutable::parse((string) $status['received_at']) : null;
        $silent = $received === null || $received->lt(now()->subSeconds($silentAfter));

        $phones = $this->phones();
        $handover = $this->monitor->handoverFailures();
        $outboxWaiting = $kafka ? OutboxMessage::query()
            ->where('type', CampaignPushChannel::OUTBOX_TYPE)
            ->where('status', OutboxMessage::PENDING)
            ->where('created_at', '<', now()->subMinutes(5))
            ->count() : 0;

        $recent = $this->monitor->recent(50);
        $appleRefused = collect($recent)->contains(fn (array $r): bool => $r['reason'] === PushReasons::APPLE_KEY_MISSING
            && CarbonImmutable::parse($r['at'])->gt(now()->subDay()));

        $problems = [];
        if (! $this->flags->active('push-notifications')) {
            $problems[] = 'switched_off';
        }
        if (! $kafka) {
            $problems[] = 'push_service_off';
            if (! $this->apiSender->isConfigured()) {
                $problems[] = 'api_fcm_missing';
            }
        } elseif ($status === null) {
            $problems[] = 'service_never_heard';
        } elseif ($silent) {
            $problems[] = 'service_silent';
        } else {
            if (! ($status['reading'] ?? false)) {
                $problems[] = 'service_not_reading';
            }
            if (! ($status['providers']['fcm']['configured'] ?? false)) {
                $problems[] = 'fcm_missing';
            }
        }
        if ($appleRefused) {
            $problems[] = 'apple_key_missing';
        }
        if ($handover['last_hour'] > 0) {
            $problems[] = 'handover_failing';
        }
        if ($outboxWaiting > 0) {
            $problems[] = 'outbox_backlog';
        }
        if (array_sum(array_column($phones, 'with_token')) === 0) {
            $problems[] = 'no_tokens';
        }

        return [
            'ok' => $problems === [],
            'problems' => $problems,
            'kafka' => $kafka,
            'api_sender_configured' => $this->apiSender->isConfigured(),
            'service' => $status === null ? null : $status + ['silent' => $silent],
            'phones' => $phones,
            'handover_failures' => $handover,
            'outbox_waiting' => $outboxWaiting,
            'recent' => $recent,
        ];
    }

    /**
     * The problems only, for the alerts (ops:monitor).
     *
     * @return list<string>
     */
    public function problems(): array
    {
        return $this->report()['problems'];
    }

    /**
     * Phones per app and system: how many have a push token that still
     * works, and how many have none (notifications not allowed, or a build
     * without Firebase).
     *
     * @return list<array{app: string, platform: string, phones: int, with_token: int, without_token: int}>
     */
    private function phones(): array
    {
        return DB::table('device_tokens')
            ->selectRaw('app, platform, count(*) as phones, count(token) filter (where unregistered_at is null) as with_token')
            ->groupBy('app', 'platform')
            ->orderBy('app')->orderBy('platform')
            ->get()
            ->map(fn (object $r): array => [
                'app' => (string) $r->app,
                'platform' => (string) $r->platform,
                'phones' => (int) $r->phones,
                'with_token' => (int) $r->with_token,
                'without_token' => (int) $r->phones - (int) $r->with_token,
            ])->all();
    }
}
