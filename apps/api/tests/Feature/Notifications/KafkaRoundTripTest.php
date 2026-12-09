<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Infrastructure\Kafka\KafkaConsumer;
use App\Infrastructure\Kafka\KafkaException;
use App\Infrastructure\Kafka\KafkaProducer;
use App\Infrastructure\Kafka\Librdkafka;
use App\Infrastructure\Push\KafkaPushGateway;
use App\Jobs\SendPushNotification;
use App\Models\DeviceToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Through a real Kafka: notifications reach push.notifications in the shape
 * the Push Notification Service reads, and push:results acts on what it
 * reports. Needs KAFKA_TEST_BROKERS and librdkafka (CI provides both).
 */
final class KafkaRoundTripTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $brokers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $brokers = (string) getenv('KAFKA_TEST_BROKERS');
        if ($brokers === '') {
            $this->markTestSkipped('KAFKA_TEST_BROKERS is not set.');
        }

        try {
            Librdkafka::load();
        } catch (KafkaException $e) {
            $this->markTestSkipped($e->getMessage());
        }

        $this->brokers = explode(',', $brokers);
    }

    /** @return list<array{0: string, 1: string}> */
    private function read(string $topic, int $count): array
    {
        $got = [];
        $started = time();
        (new KafkaConsumer($this->brokers, 'reader-'.uniqid()))->consume(
            $topic,
            function (string $key, string $value) use (&$got): void {
                $got[] = [$key, $value];
            },
            fn (): bool => count($got) >= $count || time() - $started > 45,
        );

        return $got;
    }

    #[Test]
    public function a_notification_reaches_kafka_in_the_services_format(): void
    {
        $topic = 'push.notifications.test-'.uniqid();
        $user = User::factory()->create();
        $device = DeviceToken::create([
            'user_id' => $user->id, 'app' => 'customer', 'install_id' => 'kafka-install-1', 'platform' => 'huawei',
            'token' => 'hw-token', 'push_service' => 'hms', 'locale' => 'fr', 'last_seen_at' => now(),
        ]);

        (new SendPushNotification($user->id, 'customer', 'Order cancelled', 'Order :reference was cancelled.', ['reference' => 'TL-7'], ['order_id' => 'o-7']))
            ->handle(new KafkaPushGateway(new KafkaProducer($this->brokers), $topic));

        $messages = $this->read($topic, 1);
        $this->assertCount(1, $messages);
        [$key, $value] = $messages[0];
        $message = json_decode($value, true);

        $this->assertSame("user:{$user->id}", $key);
        $this->assertSame(1, $message['schema']);
        $this->assertSame(['order_id' => 'o-7'], $message['data']);
        $this->assertSame([[
            'device_id' => $device->id, 'service' => 'hms', 'platform' => 'huawei', 'token' => 'hw-token',
            'title' => 'Commande annulée', 'body' => 'La commande TL-7 a été annulée.',
        ]], $message['deliveries']);
    }

    #[Test]
    public function push_results_forgets_the_tokens_the_service_reports_dead(): void
    {
        $topic = 'push.results.test-'.uniqid();
        config([
            'services.kafka.brokers' => $this->brokers,
            'services.kafka.results_topic' => $topic,
            'services.kafka.results_group' => 'api-test-'.uniqid(),
        ]);
        $user = User::factory()->create();
        $dead = DeviceToken::create(['user_id' => $user->id, 'app' => 'customer', 'install_id' => 'dead-install', 'platform' => 'android', 'token' => 'dead-token', 'push_service' => 'fcm', 'locale' => 'en', 'last_seen_at' => now()]);
        $alive = DeviceToken::create(['user_id' => $user->id, 'app' => 'customer', 'install_id' => 'alive-install', 'platform' => 'ios', 'token' => 'alive-token', 'push_service' => 'fcm', 'locale' => 'en', 'last_seen_at' => now()]);

        (new KafkaProducer($this->brokers))->send($topic, [
            ['key' => (string) $dead->id, 'value' => json_encode(['schema' => 1, 'notification_id' => 'n', 'device_id' => $dead->id, 'token' => 'dead-token', 'service' => 'fcm', 'status' => 'unregistered'])],
            ['key' => (string) $alive->id, 'value' => json_encode(['schema' => 1, 'notification_id' => 'n', 'device_id' => $alive->id, 'token' => 'alive-token', 'service' => 'fcm', 'status' => 'delivered'])],
            ['key' => 'x', 'value' => '{not json'],
        ]);

        $this->artisan('push:results', ['--max-time' => 20])->assertSuccessful();
        // Forgotten when the window is judged (PR #50 review 2).
        $this->travel((int) config('push.results.window_seconds') + 1)->seconds();
        $this->artisan('push:settle-results')->assertSuccessful();

        $this->assertNull($dead->fresh()->getAttribute('token'));
        $this->assertSame('alive-token', $alive->fresh()->getAttribute('token'));
    }

    #[Test]
    public function an_unreachable_kafka_fails_the_job_so_it_retries(): void
    {
        $this->expectException(KafkaException::class);

        (new KafkaProducer(['127.0.0.1:1'], timeoutMs: 2_000))->send('push.notifications', [['key' => 'k', 'value' => 'v']]);
    }
}
