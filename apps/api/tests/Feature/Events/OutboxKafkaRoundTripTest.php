<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Application\Events\OutboxRelay;
use App\Application\Orders\OrderStateMachine;
use App\Domain\Orders\OrderStatus;
use App\Infrastructure\Kafka\KafkaConsumer;
use App\Infrastructure\Kafka\KafkaEventPublisher;
use App\Infrastructure\Kafka\KafkaException;
use App\Infrastructure\Kafka\KafkaMessage;
use App\Infrastructure\Kafka\KafkaProducer;
use App\Infrastructure\Kafka\Librdkafka;
use App\Models\Branch;
use App\Models\Order;
use App\Models\OutboxMessage;
use App\Models\User;
use App\Support\Tracing\Trace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\JsonSchema;
use Tests\TestCase;

/**
 * Domain events through a real Kafka (audits G-87, G-181, G-73): the relay
 * publishes them on the domain's topic, keyed by order, in order, with the
 * request id and traceparent as headers. Needs KAFKA_TEST_BROKERS and
 * librdkafka (CI provides both).
 */
final class OutboxKafkaRoundTripTest extends TestCase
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
        $this->seedRoles();
    }

    /** @return list<array{0: string, 1: string, 2: array<string, string>}> */
    private function read(string $topic, int $count): array
    {
        $got = [];
        $started = time();
        (new KafkaConsumer($this->brokers, 'reader-'.uniqid()))->consume(
            $topic,
            function (string $key, string $value, array $headers) use (&$got): void {
                $got[] = [$key, $value, $headers];
            },
            fn (): bool => count($got) >= $count || time() - $started > 45,
        );

        return $got;
    }

    #[Test]
    public function an_orders_events_reach_kafka_in_order_with_their_trace(): void
    {
        $prefix = 'test-'.uniqid().'.';
        config(['events.outbox.enabled' => true, 'events.outbox.topic_prefix' => $prefix]);
        Trace::begin('req-round-trip-1', '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01');

        $order = Order::factory()->create(['branch_id' => Branch::factory()->create()->id, 'status' => OrderStatus::Placed]);
        $kitchen = User::factory()->create();
        foreach ([OrderStatus::Accepted, OrderStatus::Preparing, OrderStatus::Ready] as $status) {
            app(OrderStateMachine::class)->transition($order, $status, $kitchen);
        }

        $relay = new OutboxRelay(new KafkaEventPublisher(new KafkaProducer($this->brokers)));
        $published = 0;
        $waiting = OutboxMessage::query()->count();
        OutboxRelay::claimLeadership();
        try {
            for ($round = 0; $round < 10 && $published < $waiting; $round++) {
                $published += $relay->relayOnce()['published'];
            }
        } finally {
            OutboxRelay::releaseLeadership();
        }
        $this->assertGreaterThanOrEqual(3, $published);
        $this->assertSame(0, OutboxMessage::query()->where('status', OutboxMessage::PENDING)->count());

        $messages = $this->read($prefix.'orders', 3);
        $this->assertCount(3, $messages);

        $schemas = JsonSchema::events();
        $statuses = [];
        foreach ($messages as [$key, $value, $headers]) {
            $event = json_decode($value, true);
            $this->assertSame($order->public_id, $key);
            $this->assertSame([], $schemas->errors('order.status_changed.v1.schema.json', $event));
            $this->assertSame('req-round-trip-1', $headers['x-request-id']);
            // Same trace as the caller's, this hop's own span.
            $this->assertStringStartsWith('00-0af7651916cd43dd8448eb211c80319c-', $headers['traceparent']);
            $this->assertSame('order.status_changed', $headers['event-type']);
            $statuses[] = $event['data']['to'];
        }
        $this->assertSame(['accepted', 'preparing', 'ready'], $statuses);
    }

    #[Test]
    public function the_producer_reports_which_message_of_a_batch_was_refused(): void
    {
        $topic = 'test-'.uniqid().'.sizes';
        $producer = new KafkaProducer($this->brokers);

        // Over the broker's default 1 MB limit: refused on its own.
        $failures = $producer->publish([
            new KafkaMessage($topic, 'k', 'small one', ['x-request-id' => 'abc']),
            new KafkaMessage($topic, 'k', str_repeat('x', 2_000_000)),
            new KafkaMessage($topic, 'k2', 'small two'),
        ]);

        $this->assertSame([1], array_keys($failures));
        $this->assertNotSame('', $failures[1]);

        // Two keys, so two partitions: no order between them.
        $read = $this->read($topic, 2);
        usort($read, fn (array $a, array $b): int => strcmp($a[1], $b[1]));
        $this->assertSame(['small one', 'small two'], array_column($read, 1));
        $this->assertSame(['x-request-id' => 'abc'], $read[0][2]);
        $this->assertSame([], $read[1][2]);
    }
}
