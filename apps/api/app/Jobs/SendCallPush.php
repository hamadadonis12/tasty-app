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
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * Makes a phone ring for an in-app call, or stop ringing
 * (docs/ops/in-app-calls.md).
 *
 * "call.incoming" goes to each of the person's phones in that app:
 * - an iPhone with a call push token (PushKit): service "apns_voip", which
 *   the push service sends straight to Apple; iOS shows its own incoming
 *   call screen (CallKit) even with the app closed;
 * - any other phone: Firebase or Huawei. Android gets a high-priority data
 *   message and the app shows a full-screen incoming call; an iPhone
 *   without a call push token gets an ordinary alert.
 *
 * "call.ended" is silent and never goes through PushKit: Apple requires every
 * PushKit push to show an incoming call.
 *
 * Not kept in the inbox: a call is now or never. Not retried for long: a ring
 * that arrives after the call stopped is worse than none, so it expires with
 * the ringing.
 */
final class SendCallPush implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    /** @var array<int, int> */
    public array $backoff = [2];

    public string $notificationId;

    /**
     * @param  'call.incoming'|'call.ended'  $type
     * @param  array<string, string>  $data  call_id and, for incoming, caller_name, caller, order_reference
     */
    public function __construct(
        public readonly int $userId,
        public readonly string $app,
        public readonly string $type,
        public readonly array $data,
        public readonly string $expiresAt,
    ) {
        $this->notificationId = (string) Str::uuid();
    }

    public function handle(PushGateway $gateway): void
    {
        $now = now()->utc();
        $expires = Carbon::parse($this->expiresAt)->utc();

        if ($expires->lessThanOrEqualTo($now)) {
            return;
        }

        $incoming = $this->type === 'call.incoming';
        $replace = ['name' => $this->data['caller_name'] ?? '', 'reference' => $this->data['order_reference'] ?? ''];

        $deliveries = [];
        $devices = DeviceToken::where('user_id', $this->userId)->where('app', $this->app)->orderBy('id')->get();

        foreach ($devices as $device) {
            $locale = $device->getAttribute('locale');
            $title = $incoming ? (string) __('Incoming call', [], $locale) : '';
            $body = match (true) {
                ! $incoming => '',
                $replace['name'] === '' => (string) __('Someone is calling you about order :reference.', $replace, $locale),
                default => (string) __(':name is calling you about order :reference.', $replace, $locale),
            };
            $voip = (string) $device->getAttribute('voip_token');
            $token = (string) $device->getAttribute('token');
            $platform = (string) $device->getAttribute('platform');

            if ($incoming && $platform === 'ios' && $voip !== '') {
                $deliveries[] = ['device_id' => (int) $device->getKey(), 'service' => 'apns_voip', 'platform' => $platform, 'token' => $voip, 'title' => $title, 'body' => $body];

                continue;
            }

            if ($token === '') {
                continue;
            }

            $service = $device->getAttribute('push_service');
            $service = $service === 'fcm' || $service === 'hms' ? $service : ($platform === 'huawei' ? 'hms' : 'fcm');

            $deliveries[] = ['device_id' => (int) $device->getKey(), 'service' => $service, 'platform' => $platform, 'token' => $token, 'title' => $title, 'body' => $body];
        }

        if ($deliveries === []) {
            return;
        }

        $gateway->publish("user:{$this->userId}", [
            'schema' => 1,
            'id' => $this->notificationId,
            'app' => $this->app,
            'created_at' => $now->toIso8601ZuluString(),
            'expires_at' => $expires->toIso8601ZuluString(),
            'data' => array_map('strval', ['type' => $this->type] + $this->data),
            'deliveries' => $deliveries,
        ]);
    }

    /**
     * Every try failed: nothing was handed over, so no phone gets it. Said
     * loudly (log, Push health page, alert) instead of only landing among
     * the failed jobs.
     */
    public function failed(Throwable $e): void
    {
        app(PushMonitor::class)->handoverFailed('call', $e, $this->userId);
    }
}
