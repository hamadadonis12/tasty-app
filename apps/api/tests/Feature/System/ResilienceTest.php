<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Application\Events\OutboxRelay;
use App\Application\Orders\OrderStateMachine;
use App\Domain\Orders\OrderStatus;
use App\Domain\Providers\RealtimeTransport;
use App\Infrastructure\Kafka\KafkaException;
use App\Infrastructure\Kafka\KafkaProducer;
use App\Infrastructure\Push\FcmPushSender;
use App\Infrastructure\Push\KafkaPushGateway;
use App\Infrastructure\Sms\AfricasTalkingSmsSender;
use App\Models\Branch;
use App\Models\Order;
use App\Models\OutboxMessage;
use App\Models\User;
use App\Support\Resilience\CircuitBreaker;
use App\Support\Resilience\CircuitOpenException;
use App\Support\Resilience\Resilience;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Repository as CacheContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\RecordingEventPublisher;
use Tests\TestCase;

/**
 * Timeouts, retries and circuit breakers between services (audit G-96): one
 * slow or broken dependency must not hold up requests or workers.
 */
final class ResilienceTest extends TestCase
{
    use RefreshDatabase;

    private int $now = 1_000_000;

    protected function setUp(): void
    {
        parent::setUp();
        config(['resilience.http.retry_base_ms' => 1]);
    }

    private function breaker(?CacheContract $cache = null, int $threshold = 3, int $open = 30): CircuitBreaker
    {
        return new CircuitBreaker('test', $cache ?? app('cache')->store(), $threshold, $open, fn (): int => $this->now);
    }

    private function failOnce(CircuitBreaker $breaker, ?\Throwable $e = null): void
    {
        try {
            $breaker->call(fn () => throw ($e ?? new ConnectionException('Connection refused')));
        } catch (ConnectionException|RuntimeException) {
        }
    }

    #[Test]
    public function the_breaker_opens_after_repeated_failures_and_then_refuses_without_calling(): void
    {
        $breaker = $this->breaker();

        $this->failOnce($breaker);
        $this->failOnce($breaker);
        $this->assertSame(CircuitBreaker::CLOSED, $breaker->state());
        $this->failOnce($breaker);
        $this->assertSame(CircuitBreaker::OPEN, $breaker->state());

        $called = false;
        try {
            $breaker->call(function () use (&$called): void {
                $called = true;
            });
            $this->fail('An open breaker must refuse.');
        } catch (CircuitOpenException $e) {
            $this->assertSame('test', $e->service);
            $this->assertSame(30, $e->retryAfterSeconds);
        }
        $this->assertFalse($called);
    }

    #[Test]
    public function a_success_in_between_starts_the_count_again(): void
    {
        $breaker = $this->breaker();

        $this->failOnce($breaker);
        $this->failOnce($breaker);
        $this->assertSame('ok', $breaker->call(fn () => 'ok'));
        $this->failOnce($breaker);
        $this->failOnce($breaker);

        $this->assertSame(CircuitBreaker::CLOSED, $breaker->state());
    }

    #[Test]
    public function after_the_pause_one_probe_goes_through_and_its_result_decides(): void
    {
        $breaker = $this->breaker();
        foreach (range(1, 3) as $_) {
            $this->failOnce($breaker);
        }

        $this->now += 31;
        $this->assertSame(CircuitBreaker::HALF_OPEN, $breaker->state());

        // While the probe is in flight, everybody else is still refused.
        $other = null;
        $result = $breaker->call(function () use ($breaker, &$other): string {
            try {
                $breaker->call(fn () => 'second caller');
            } catch (CircuitOpenException $e) {
                $other = $e;
            }

            return 'probe';
        });

        $this->assertSame('probe', $result);
        $this->assertInstanceOf(CircuitOpenException::class, $other);
        $this->assertSame(CircuitBreaker::CLOSED, $breaker->state());
    }

    #[Test]
    public function a_failed_probe_opens_the_breaker_again_at_once(): void
    {
        $breaker = $this->breaker();
        foreach (range(1, 3) as $_) {
            $this->failOnce($breaker);
        }
        $this->now += 31;

        $this->failOnce($breaker);

        $this->assertSame(CircuitBreaker::OPEN, $breaker->state());
    }

    #[Test]
    public function failures_that_are_not_the_services_fault_do_not_count(): void
    {
        $breaker = $this->breaker();

        foreach (range(1, 5) as $_) {
            try {
                $breaker->call(fn () => throw new RuntimeException('Invalid phone number'), Resilience::outage(...));
            } catch (RuntimeException) {
            }
        }

        $this->assertSame(CircuitBreaker::CLOSED, $breaker->state());
    }

    #[Test]
    public function every_worker_shares_one_breaker_through_the_cache(): void
    {
        $cache = new Repository(new ArrayStore);
        $first = $this->breaker($cache);
        $second = $this->breaker($cache);

        foreach (range(1, 3) as $_) {
            $this->failOnce($first);
        }

        $this->assertSame(CircuitBreaker::OPEN, $second->state());
    }

    #[Test]
    public function a_broken_cache_never_stops_the_call(): void
    {
        $cache = $this->createMock(CacheContract::class);
        $cache->method('get')->willThrowException(new RuntimeException('Redis is down'));
        $cache->method('add')->willThrowException(new RuntimeException('Redis is down'));

        $this->assertSame('sent', $this->breaker($cache)->call(fn () => 'sent'));
    }

    #[Test]
    public function the_sms_provider_failing_opens_its_breaker_so_jobs_fail_fast(): void
    {
        Http::fake(['*' => Http::response('Service Unavailable', 503)]);
        $sms = new AfricasTalkingSmsSender('user', 'key');

        foreach (range(1, 5) as $_) {
            try {
                $sms->send('+243810000001', 'Code 123456');
            } catch (RuntimeException) {
            }
        }
        Http::assertSentCount(5);

        $this->expectException(CircuitOpenException::class);
        try {
            $sms->send('+243810000001', 'Code 123456');
        } finally {
            Http::assertSentCount(5);
        }
    }

    #[Test]
    public function a_refused_message_is_not_an_outage(): void
    {
        Http::fake(['*' => Http::response(['SMSMessageData' => ['Recipients' => [['statusCode' => 403, 'status' => 'InvalidPhoneNumber']]]], 201)]);
        $sms = new AfricasTalkingSmsSender('user', 'key');

        foreach (range(1, 8) as $_) {
            try {
                $sms->send('+243810000001', 'Code');
            } catch (RuntimeException $e) {
                $this->assertNotInstanceOf(CircuitOpenException::class, $e);
            }
        }

        $this->assertSame(CircuitBreaker::CLOSED, app(Resilience::class)->breaker('sms')->state());
    }

    #[Test]
    public function a_connection_that_never_opened_is_retried(): void
    {
        $tries = 0;
        Http::fake(function () use (&$tries) {
            $tries++;

            return $tries === 1
                ? throw new ConnectionException('cURL error 7: Failed to connect to api.africastalking.com port 443: Connection refused')
                : Http::response(['SMSMessageData' => ['Recipients' => [['statusCode' => 101, 'messageId' => 'ATX1']]]], 201);
        });

        $result = (new AfricasTalkingSmsSender('user', 'key'))->send('+243810000001', 'Code');
        $this->assertSame('ATX1', $result['reference']);
        $this->assertSame(2, $tries);
    }

    #[Test]
    public function a_request_that_may_have_reached_the_provider_is_not_repeated(): void
    {
        // A read timeout may mean the provider got it: not repeated here, so
        // nobody receives the same code twice. The job decides.
        $tries = 0;
        Http::fake(function () use (&$tries) {
            $tries++;

            throw new ConnectionException('cURL error 28: Operation timed out after 8001 milliseconds with 0 bytes received');
        });

        try {
            (new AfricasTalkingSmsSender('user', 'key'))->send('+243810000001', 'Code');
        } catch (ConnectionException) {
        }
        $this->assertSame(1, $tries);
    }

    #[Test]
    public function outbound_calls_have_short_timeouts(): void
    {
        $options = app(Resilience::class)->http()->getOptions();

        $this->assertSame(3.0, (float) $options['connect_timeout']);
        $this->assertSame(8.0, (float) $options['timeout']);
    }

    #[Test]
    public function firebase_failing_opens_its_breaker(): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'at'], 200),
            'fcm.googleapis.com/*' => Http::response(['error' => ['status' => 'UNAVAILABLE']], 503),
        ]);
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $pem);
        $fcm = new FcmPushSender(['project_id' => 'p', 'client_email' => 'c@p.iam.gserviceaccount.com', 'private_key' => $pem]);

        foreach (range(1, 5) as $_) {
            try {
                $fcm->send('tok', 't', 'b');
            } catch (RuntimeException) {
            }
        }

        $this->expectException(CircuitOpenException::class);
        $fcm->send('tok', 't', 'b');
    }

    #[Test]
    public function a_dead_realtime_server_stops_costing_requests_time_but_the_order_still_moves(): void
    {
        $calls = 0;
        $this->app->instance(RealtimeTransport::class, new class($calls) implements RealtimeTransport
        {
            public function __construct(public int &$calls) {}

            public function publish(string $channel, string $type, array $payload): void
            {
                $this->calls++;

                throw new ConnectionException('Connection refused');
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function name(): string
            {
                return 'dead';
            }
        });
        $this->app->forgetInstance(OrderStateMachine::class);

        $order = Order::factory()->create(['branch_id' => Branch::factory()->create()->id, 'status' => OrderStatus::Placed]);
        $kitchen = User::factory()->create();

        // Four audiences per order update: three failures open the breaker.
        app(OrderStateMachine::class)->transition($order, OrderStatus::Accepted, $kitchen);
        $this->assertSame(3, $calls);

        app(OrderStateMachine::class)->transition($order, OrderStatus::Preparing, $kitchen);
        $this->assertSame(3, $calls, 'While open, the dead server is not called at all.');
        $this->assertSame(OrderStatus::Preparing, $order->fresh()->status);
    }

    #[Test]
    public function kafka_down_fails_push_jobs_fast_after_a_few_tries(): void
    {
        if (! extension_loaded('ffi')) {
            $this->markTestSkipped('FFI is not loaded.');
        }

        $gateway = new KafkaPushGateway(new KafkaProducer(['127.0.0.1:1'], timeoutMs: 300), 'push.notifications');

        foreach (range(1, 3) as $_) {
            try {
                $gateway->publish('user:1', ['data' => []]);
            } catch (KafkaException) {
            }
        }

        $started = microtime(true);
        try {
            $gateway->publish('user:1', ['data' => []]);
            $this->fail('Expected the breaker to refuse.');
        } catch (CircuitOpenException) {
        }
        $this->assertLessThan(0.1, microtime(true) - $started);
    }

    #[Test]
    public function the_outbox_relay_waits_out_an_open_kafka_breaker_without_using_up_attempts(): void
    {
        $publisher = new RecordingEventPublisher;
        $publisher->throw = new CircuitOpenException('kafka', 20);
        $id = (string) Str::uuid();
        $row = OutboxMessage::query()->create([
            'event_id' => $id, 'topic' => 'tastylife.orders', 'type' => 'order.status_changed', 'partition_key' => 'o',
            'payload' => ['id' => $id], 'headers' => [], 'status' => 'pending', 'attempts' => 0, 'available_at' => now(), 'created_at' => now(),
        ]);

        OutboxRelay::claimLeadership();
        try {
            $this->assertSame(['published' => 0, 'failed' => 0, 'dead' => 0], (new OutboxRelay($publisher))->relayOnce());
        } finally {
            OutboxRelay::releaseLeadership();
        }
        $this->assertSame(0, $row->fresh()->getAttribute('attempts'));
    }
}
