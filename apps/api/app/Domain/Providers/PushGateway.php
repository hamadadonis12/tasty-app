<?php

declare(strict_types=1);

namespace App\Domain\Providers;

/**
 * Hands a notification to whatever delivers push.
 *
 * In production that is Kafka: the message goes on the push.notifications
 * topic, the Push Notification Service (apps/push-notifications) sends it
 * through Firebase or Huawei Push Kit, and reports each phone's outcome on
 * push.results, which `php artisan push:results` reads back.
 *
 * Without Kafka (development, tests) the API sends directly through FCM, or
 * logs, so nothing above this needs to know which one is running.
 *
 * Service "apns_voip" makes an iPhone ring for an in-app call (SendCallPush):
 * the token is the phone's PushKit token, and only the push service can
 * send it (docs/ops/in-app-calls.md).
 *
 * Service "apns" is an iPhone Live Activity update (SendLiveActivityUpdate):
 * the push service sends it to Apple directly, with the push token of that
 * one card; only the push service can.
 *
 * The message has the shape the service reads; see
 * apps/push-notifications/src/contract.ts.
 *
 * @phpstan-type Delivery array{device_id: int, service: 'fcm'|'hms'|'apns'|'apns_voip', platform: string, token: string, title: string, body: string}
 * @phpstan-type Notification array{schema: int, id: string, app: string, created_at: string, expires_at: string, data: array<string, string>, deliveries: list<Delivery>}
 */
interface PushGateway
{
    /**
     * @param  Notification  $notification
     *
     * @throws \Throwable when it could not be handed over; the job retries
     */
    public function publish(string $key, array $notification): void;

    public function name(): string;
}
