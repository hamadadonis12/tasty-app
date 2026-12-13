<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Application\Devices\PushMonitor;
use App\Domain\Providers\PushGateway;
use App\Models\DeviceToken;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * One notification to every phone a person has with a push token.
 *
 * The title and body are translation keys, rendered here per phone in the
 * language that phone uses. The API does not talk to Firebase or Huawei: the
 * rendered notification goes to the push gateway - Kafka in production, read
 * by the Push Notification Service - which sends it and reports back dead
 * tokens. Handing it over is what this job retries.
 */
final class SendPushNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60];

    /**
     * @param  array<string, string|int>  $replace
     * @param  array<string, string>  $data
     */
    public function __construct(
        public readonly int $userId,
        public readonly string $app,
        public readonly string $title,
        public readonly string $body,
        public readonly array $replace = [],
        public readonly array $data = [],
        public ?string $notificationId = null,
        // When the news is stale (an offer's deadline); the configured
        // default after now without it. ISO 8601.
        public readonly ?string $expiresAt = null,
    ) {
        // Fixed once, so a retry is recognisably the same notification.
        $this->notificationId ??= (string) Str::uuid();
    }

    public function handle(PushGateway $gateway): void
    {
        $now = now()->utc();

        // A delivery offer that ran out while this waited in the queue is not
        // worth waking anyone for (RM-47).
        if ($this->expiresAt !== null && Carbon::parse($this->expiresAt)->lessThanOrEqualTo($now)) {
            return;
        }

        $deliveries = DeviceToken::where('user_id', $this->userId)
            ->where('app', $this->app)
            ->whereNotNull('token')
            ->orderBy('id')
            ->get()
            ->map(fn (DeviceToken $device): array => [
                'device_id' => (int) $device->getKey(),
                'service' => $this->serviceFor($device),
                'platform' => (string) $device->getAttribute('platform'),
                'token' => (string) $device->getAttribute('token'),
                'title' => (string) __($this->title, $this->replace, $device->getAttribute('locale')),
                'body' => (string) __($this->body, $this->replace, $device->getAttribute('locale')),
            ])
            ->values()
            ->all();

        if ($deliveries === []) {
            return;
        }

        $gateway->publish("user:{$this->userId}", [
            'schema' => 1,
            'id' => (string) $this->notificationId,
            'app' => $this->app,
            'created_at' => $now->toIso8601ZuluString(),
            // A notification still undelivered after this is stale (a driver
            // "on the way" an hour later), and the service drops it.
            'expires_at' => ($this->expiresAt !== null
                ? Carbon::parse($this->expiresAt)->utc()
                : $now->copy()->addMinutes((int) config('services.push.ttl_minutes', 60)))->toIso8601ZuluString(),
            'data' => array_map('strval', $this->data),
            'deliveries' => $deliveries,
        ]);
    }

    /** @return 'fcm'|'hms' */
    private function serviceFor(DeviceToken $device): string
    {
        $service = $device->getAttribute('push_service');

        if ($service === 'fcm' || $service === 'hms') {
            return $service;
        }

        return $device->getAttribute('platform') === 'huawei' ? 'hms' : 'fcm';
    }

    /**
     * Every try failed: nothing was handed over, so no phone gets it. Said
     * loudly (log, Push health page, alert) instead of only landing among
     * the failed jobs.
     */
    public function failed(Throwable $e): void
    {
        app(PushMonitor::class)->handoverFailed('notification', $e, $this->userId);
    }
}
