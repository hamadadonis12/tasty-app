<?php

declare(strict_types=1);

namespace App\Application\Notifications;

use App\Domain\Providers\PushGateway;
use App\Models\OutboxMessage;
use App\Support\Tracing\Trace;

/**
 * How a campaign's push leaves the API (close-out: marketing and push).
 *
 * With Kafka set up (config marketing.use_outbox), each push is written to
 * the transactional outbox in the same database transaction that marks the
 * customer's message as sent. `php artisan outbox:relay` then publishes it
 * on the push.notifications topic, and the Push Notification Service
 * (apps/push-notifications) sends it at its own pace (PUSH_MAX_PER_SECOND).
 * Nothing is lost when Kafka is down, and nothing is pushed for a message
 * whose transaction rolled back.
 *
 * Without Kafka (development, tests) the push goes straight to the push
 * gateway, as broadcasts do.
 *
 * The outbox row's payload is the push.notification message itself
 * (docs/events/push.notification.v1.schema.json), not a domain-event
 * envelope: the push service reads it as it reads every other push. Its type
 * "push.notification" is not a partner webhook type, so partner webhooks
 * never see it (PartnerScopes::EVENT_TYPES).
 */
final class CampaignPushChannel
{
    public const OUTBOX_TYPE = 'push.notification';

    public function __construct(private readonly PushGateway $gateway) {}

    public static function viaOutbox(): bool
    {
        return (bool) config('marketing.use_outbox');
    }

    /**
     * @param  array{schema: int, id: string, app: string, created_at: string, expires_at: string, data: array<string, string>, deliveries: list<array{device_id: int, service: 'fcm'|'hms'|'apns'|'apns_voip', platform: string, token: string, title: string, body: string}>}  $notification
     */
    public function send(int $userId, array $notification): void
    {
        if (! self::viaOutbox()) {
            $this->gateway->publish("user:{$userId}", $notification);

            return;
        }

        $now = now();
        OutboxMessage::query()->create([
            // The notification's id: one row per message, however often a
            // batch is retried.
            'event_id' => $notification['id'],
            'topic' => (string) config('services.kafka.notifications_topic', 'push.notifications'),
            'type' => self::OUTBOX_TYPE,
            'partition_key' => "user:{$userId}",
            'payload' => $notification,
            'headers' => Trace::headers() + ['event-type' => self::OUTBOX_TYPE],
            'status' => OutboxMessage::PENDING,
            'attempts' => 0,
            'available_at' => $now,
            'created_at' => $now,
        ]);
    }
}
