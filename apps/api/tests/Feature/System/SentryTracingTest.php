<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Support\Tracing\Trace;
use Illuminate\Support\Facades\Context;
use PHPUnit\Framework\Attributes\Test;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\State\Hub;
use Sentry\Tracing\TransactionContext;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Tests\TestCase;

/**
 * Sentry performance tracing in the same trace as the logs and Kafka
 * headers (tracker G-73).
 */
final class SentryTracingTest extends TestCase
{
    private const PARENT = '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01';

    /** @var list<Event> */
    private array $sent = [];

    protected function tearDown(): void
    {
        Context::flush();
        parent::tearDown();
    }

    private function withTracing(callable $work): void
    {
        $sent = &$this->sent;
        $transport = new class($sent) implements TransportInterface
        {
            /** @param list<Event> $sent */
            public function __construct(private array &$sent) {}

            public function send(Event $event): Result
            {
                $this->sent[] = $event;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };

        $client = ClientBuilder::create(['dsn' => 'https://key@sentry.example/1', 'traces_sample_rate' => 1.0])
            ->setTransport($transport)->getClient();
        $previous = SentrySdk::getCurrentHub();
        $hub = new Hub($client);
        SentrySdk::setCurrentHub($hub);

        try {
            // As Sentry's own middleware does before ours runs.
            $transaction = $hub->startTransaction(TransactionContext::make()->setName('GET /api/v1/health')->setOp('http.server'));
            $hub->setSpan($transaction);
            $work();
            $transaction->finish();
        } finally {
            SentrySdk::setCurrentHub($previous);
        }
    }

    #[Test]
    public function a_portals_traceparent_becomes_the_sentry_transactions_trace(): void
    {
        $this->withTracing(function (): void {
            Trace::begin('portal-req-1', self::PARENT);

            $transaction = SentrySdk::getCurrentHub()->getTransaction();
            $this->assertNotNull($transaction);
            $this->assertSame('0af7651916cd43dd8448eb211c80319c', (string) $transaction->getTraceId());
            $this->assertSame('b7ad6b7169203331', (string) $transaction->getParentSpanId());

            // The Kafka headers name this transaction as the parent, so the
            // push service's step hangs under it.
            $this->assertSame('00-0af7651916cd43dd8448eb211c80319c-'.$transaction->getSpanId().'-01', Trace::traceparent());
            $this->assertSame('0af7651916cd43dd8448eb211c80319c', Context::get('trace_id'));
        });

        $this->assertCount(1, $this->sent);
        $this->assertSame('0af7651916cd43dd8448eb211c80319c', (string) $this->sent[0]->getContexts()['trace']['trace_id']);
    }

    #[Test]
    public function without_a_callers_trace_the_logs_use_sentrys(): void
    {
        $this->withTracing(function (): void {
            Trace::begin('req-2');

            $transaction = SentrySdk::getCurrentHub()->getTransaction();
            $this->assertNotNull($transaction);
            $this->assertSame((string) $transaction->getTraceId(), Context::get('trace_id'));
        });
    }

    #[Test]
    public function the_sample_rate_is_a_setting_and_off_by_default(): void
    {
        $this->assertFalse((float) config('sentry.traces_sample_rate') > 0, 'off unless SENTRY_TRACES_SAMPLE_RATE is set');
        $this->assertStringContainsString('SENTRY_TRACES_SAMPLE_RATE: ${SENTRY_TRACES_SAMPLE_RATE:-0.1}', (string) file_get_contents(base_path('../../deploy/compose.yml')), 'production suggests 0.1');
    }
}
