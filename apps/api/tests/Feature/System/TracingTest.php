<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Support\Tracing\Trace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\Test;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\State\Hub;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Tests\Support\RecordTraceJob;
use Tests\TestCase;

/**
 * Request ids and W3C trace context (audits G-73, G-23): every request gets
 * or keeps one, and it reaches log lines, queued jobs, Kafka headers and
 * Sentry reports.
 */
final class TracingTest extends TestCase
{
    use RefreshDatabase;

    private const PARENT = '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01';

    protected function tearDown(): void
    {
        Context::flush();
        parent::tearDown();
    }

    #[Test]
    public function a_request_without_an_id_gets_one_and_a_new_trace(): void
    {
        $response = $this->getJson('/api/v1/health');

        $id = (string) $response->headers->get('X-Request-Id');
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $id);
        $this->assertSame($id, Trace::requestId());
        $this->assertMatchesRegularExpression('/^00-[0-9a-f]{32}-[0-9a-f]{16}-01$/', (string) Trace::traceparent());
    }

    #[Test]
    public function a_callers_traceparent_is_joined_with_a_span_of_our_own(): void
    {
        $this->getJson('/api/v1/health', ['X-Request-Id' => 'portal-req-1', 'traceparent' => self::PARENT])
            ->assertHeader('X-Request-Id', 'portal-req-1');

        $this->assertSame('0af7651916cd43dd8448eb211c80319c', Context::get('trace_id'));
        $parent = (string) Trace::traceparent();
        $this->assertStringStartsWith('00-0af7651916cd43dd8448eb211c80319c-', $parent);
        $this->assertNotSame(self::PARENT, $parent, 'This hop has its own span id.');
        $this->assertSame(['x-request-id' => 'portal-req-1', 'traceparent' => $parent], Trace::headers());
    }

    #[Test]
    public function a_malformed_traceparent_starts_a_new_trace(): void
    {
        foreach (['garbage', '00-00000000000000000000000000000000-b7ad6b7169203331-01', "00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01\nx"] as $bad) {
            $this->getJson('/api/v1/health', ['traceparent' => $bad]);
            $this->assertNotSame('0af7651916cd43dd8448eb211c80319c', Context::get('trace_id'));
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) Context::get('trace_id'));
        }
    }

    #[Test]
    public function every_log_line_carries_the_request_id(): void
    {
        $handler = new TestHandler;
        Log::getLogger()->pushHandler($handler);

        Trace::begin('req-log-1');
        Log::warning('Realtime push failed; the event is still durable and pollable.');

        $record = $handler->getRecords()[0];
        $this->assertSame('req-log-1', $record->extra['request_id']);
        $this->assertArrayHasKey('trace_id', $record->extra);
        $this->assertArrayNotHasKey('traceparent', $record->extra);
    }

    #[Test]
    public function a_queued_job_runs_under_the_request_that_queued_it(): void
    {
        config(['queue.default' => 'database']);

        Trace::begin('req-job-1', self::PARENT);
        $traceparent = Trace::traceparent();
        RecordTraceJob::dispatch();

        // The worker is another process: nothing of the request is left.
        Context::flush();
        $this->assertNull(Trace::requestId());

        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true])->assertSuccessful();

        $this->assertSame([
            'request_id' => 'req-job-1',
            'headers' => ['x-request-id' => 'req-job-1', 'traceparent' => $traceparent],
        ], Cache::get('trace-seen-by-job'));
    }

    #[Test]
    public function error_reports_are_tagged_with_the_request_and_the_release(): void
    {
        $transport = new class implements TransportInterface
        {
            /** @var list<Event> */
            public array $events = [];

            public function send(Event $event): Result
            {
                $this->events[] = $event;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };

        $client = ClientBuilder::create(['dsn' => 'https://key@sentry.example/1', 'release' => config('sentry.release')])
            ->setTransport($transport)->getClient();
        $previous = SentrySdk::getCurrentHub();
        SentrySdk::setCurrentHub(new Hub($client));

        try {
            Trace::begin('req-sentry-1', self::PARENT);
            \Sentry\captureMessage('Something broke');
        } finally {
            SentrySdk::setCurrentHub($previous);
        }

        $tags = $transport->events[0]->getTags();
        $this->assertSame('req-sentry-1', $tags['request_id']);
        $this->assertSame('0af7651916cd43dd8448eb211c80319c', $tags['trace_id']);
    }

    #[Test]
    public function the_release_reported_is_the_deployed_version(): void
    {
        $config = require base_path('config/sentry.php');

        $this->assertArrayHasKey('release', $config);
        // The package's own settings are still there underneath.
        $this->assertArrayHasKey('breadcrumbs', config('sentry'));
        $this->assertSame(env('SENTRY_RELEASE', env('APP_VERSION')), config('sentry.release'));
    }
}
