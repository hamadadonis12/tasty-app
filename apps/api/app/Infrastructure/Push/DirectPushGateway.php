<?php

declare(strict_types=1);

namespace App\Infrastructure\Push;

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
 * be; if every phone failed, the job retries.
 */
final class DirectPushGateway implements PushGateway
{
    public function __construct(
        private readonly PushSender $sender,
        private readonly PushResultHandler $results,
    ) {}

    public function publish(string $key, array $notification): void
    {
        $failures = 0;

        foreach ($notification['deliveries'] as $delivery) {
            if ($delivery['service'] !== 'fcm') {
                Log::info('Huawei push needs the Push Notification Service (KAFKA_BROKERS); not sent.', ['device' => $delivery['device_id']]);

                continue;
            }

            try {
                $outcome = $this->sender->send($delivery['token'], $delivery['title'], $delivery['body'], $notification['data']);

                if ($outcome['unregistered']) {
                    $this->results->handle([
                        'device_id' => $delivery['device_id'],
                        'token' => $delivery['token'],
                        'status' => 'unregistered',
                    ]);
                }
            } catch (Throwable $e) {
                $failures++;
                Log::warning('Push notification failed for one device.', [
                    'provider' => $this->sender->name(),
                    'device' => $delivery['device_id'],
                    'error' => $e->getMessage(),
                ]);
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
}
