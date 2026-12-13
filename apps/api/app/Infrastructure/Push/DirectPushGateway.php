<?php

declare(strict_types=1);

namespace App\Infrastructure\Push;

use App\Application\Devices\PushMonitor;
use App\Application\Devices\PushResultHandler;
use App\Domain\Providers\PushGateway;
use App\Domain\Providers\PushSender;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Sends from the API itself, for when Kafka is not configured (development,
 * tests, a server without the push service).
 *
 * Firebase phones go through the FCM sender (or the log without a service
 * account). Huawei phones need the Push Notification Service and are only
 * logged here. Outcomes are handled exactly as the service's results would
 * be, delivered ones included; if every phone failed, the job retries.
 */
final class DirectPushGateway implements PushGateway
{
    public function __construct(
        private readonly PushSender $sender,
        private readonly PushResultHandler $results,
        private readonly PushMonitor $monitor = new PushMonitor,
    ) {}

    public function publish(string $key, array $notification): void
    {
        $failures = 0;

        foreach ($notification['deliveries'] as $delivery) {
            if ($delivery['service'] !== 'fcm') {
                Log::info(match ($delivery['service']) {
                    'apns' => 'iPhone Live Activity updates need the Push Notification Service (KAFKA_BROKERS); not sent.',
                    'apns_voip' => 'iPhone call pushes (PushKit) need the Push Notification Service (KAFKA_BROKERS); not sent.',
                    default => 'Huawei push needs the Push Notification Service (KAFKA_BROKERS); not sent.',
                }, ['device' => $delivery['device_id']]);
                $this->keep($notification['id'], $delivery, 'needs_push_service: this phone can only be reached through the push service (KAFKA_BROKERS is not set).');

                continue;
            }

            try {
                $outcome = $this->sender->send($delivery['token'], $delivery['title'], $delivery['body'], $notification['data']);

                // Every real outcome is counted, delivered ones too, as the
                // push service reports them: a window is judged by how many
                // phones were reached, so a sender that reported only its
                // dead tokens would look broken and keep them (NF-154). The
                // log stand-in reaches nobody and says nothing about phones.
                if ($outcome['simulated']) {
                    // Nothing was sent: shown on the Push health page, not
                    // counted as a phone's result.
                    $this->keep($notification['id'], $delivery, 'not_configured: FCM_CREDENTIALS is not set on the API, so iPhone and Android notifications are not sent.');
                } else {
                    $this->results->handle([
                        'device_id' => $delivery['device_id'],
                        'token' => $delivery['token'],
                        'service' => 'fcm',
                        'status' => $outcome['unregistered'] ? 'unregistered' : ($outcome['delivered'] ? 'delivered' : 'failed'),
                    ]);
                }
            } catch (Throwable $e) {
                $failures++;
                Log::warning('Push notification failed for one device.', [
                    'provider' => $this->sender->name(),
                    'device' => $delivery['device_id'],
                    'error' => $e->getMessage(),
                ]);
                $this->keep($notification['id'], $delivery, $e->getMessage());
            }
        }

        if ($notification['deliveries'] !== [] && $failures === count($notification['deliveries'])) {
            throw new RuntimeException('Push failed on every device.');
        }
    }

    public function name(): string
    {
        return 'direct:'.$this->sender->name();
    }

    /**
     * A phone this push did not reach, with why, for the Push health page.
     *
     * @param  array{device_id: int, service: string}  $delivery
     */
    private function keep(string $notificationId, array $delivery, string $error): void
    {
        $this->monitor->record([
            'notification_id' => $notificationId,
            'device_id' => $delivery['device_id'],
            'service' => $delivery['service'],
            'status' => 'failed',
            'error' => $error,
            'attempts' => 1,
        ]);
    }
}
