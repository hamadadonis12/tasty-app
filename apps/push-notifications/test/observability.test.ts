import assert from 'node:assert/strict';
import { test } from 'node:test';
import { loadConfig } from '../src/config.ts';
import { jsonLogger, withContext } from '../src/log.ts';
import { noReporter, parseDsn, sampled, sentryReporter } from '../src/sentry.ts';
import { childSpan, readTrace, traceHeaders } from '../src/trace.ts';
import { fakeFetch } from './helpers.ts';

test('the request id and traceparent are read from headers, and nothing malformed is kept', () => {
  assert.deepEqual(readTrace({ 'x-request-id': Buffer.from('req-1'), traceparent: '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01' }), {
    requestId: 'req-1',
    traceparent: '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01',
  });
  assert.deepEqual(readTrace({ 'X-Request-Id': 'Mixed-Case-OK' }), { requestId: 'Mixed-Case-OK' });
  assert.deepEqual(readTrace({ 'x-request-id': 'two\nlines', traceparent: 'garbage' }), {});
  assert.deepEqual(readTrace(undefined), {});
  assert.deepEqual(traceHeaders({ requestId: 'r' }), { 'x-request-id': 'r' });
});

test('log lines carry the request id', () => {
  const lines: string[] = [];
  withContext(jsonLogger((l) => lines.push(l)), { request_id: 'req-9', missing: undefined }).info('handled', { delivered: 1 });
  const line = JSON.parse(lines[0]!);
  assert.equal(line.request_id, 'req-9');
  assert.equal(line.delivered, 1);
  assert.equal('missing' in line, false);
});

test('Sentry is off without a DSN', async () => {
  const reporter = sentryReporter({ dsn: '', release: 'r', environment: 'e' });
  assert.equal(reporter, noReporter);
  assert.equal(reporter.enabled, false);
  await reporter.capture(new Error('nothing happens'));
  assert.equal(loadConfig({ KAFKA_BROKERS: 'k:9092' }).sentry.dsn, '');
});

test('with a DSN, an error is reported with its tags and the release', async () => {
  assert.equal(parseDsn('https://abc@o1.ingest.sentry.io/42').url, 'https://o1.ingest.sentry.io/api/42/envelope/');

  const { fetch, calls } = fakeFetch([() => new Response('{}', { status: 200 })]);
  const reporter = sentryReporter({ dsn: 'https://abc@sentry.example/7', release: 'v1.2.3', environment: 'staging', fetch });

  await reporter.capture(new Error('Kafka went away'), { request_id: 'req-5', partition: 2 });

  assert.equal(calls.length, 1);
  assert.equal(calls[0]!.url, 'https://sentry.example/api/7/envelope/');
  assert.match(String((calls[0]!.init.headers as Record<string, string>)['X-Sentry-Auth']), /sentry_key=abc/);
  const [, item, event] = String(calls[0]!.init.body).split('\n').map((l) => JSON.parse(l));
  assert.equal(item.type, 'event');
  assert.equal(event.release, 'v1.2.3');
  assert.equal(event.environment, 'staging');
  assert.deepEqual(event.tags, { service: 'push-notifications', request_id: 'req-5', partition: '2' });
  assert.equal(event.exception.values[0].value, 'Kafka went away');
});

test('a Sentry outage never breaks sending', async () => {
  const failures: string[] = [];
  const { fetch } = fakeFetch([() => { throw new Error('connection refused'); }]);
  const reporter = sentryReporter({ dsn: 'https://abc@sentry.example/7', release: 'r', environment: 'e', fetch, onFailure: (r) => failures.push(r) });

  await reporter.capture('not even an Error');

  assert.deepEqual(failures, ['connection refused']);
});

test('the release falls back to the deployed version', () => {
  const config = loadConfig({ KAFKA_BROKERS: 'k:9092', SENTRY_DSN: 'https://a@s.example/1', APP_VERSION: '2026.12.03' });
  assert.deepEqual(config.sentry, { dsn: 'https://a@s.example/1', release: '2026.12.03', environment: 'production', tracesSampleRate: 0 });
});

test('this service continues the API trace with its own step (G-73)', () => {
  const span = childSpan({ traceparent: '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01' });
  assert.equal(span.traceId, '0af7651916cd43dd8448eb211c80319c');
  assert.equal(span.parentSpanId, 'b7ad6b7169203331');
  assert.equal(span.sampled, true);
  assert.match(span.traceparent, /^00-0af7651916cd43dd8448eb211c80319c-[0-9a-f]{16}-01$/);
  assert.notEqual(span.spanId, 'b7ad6b7169203331');
  assert.deepEqual(traceHeaders({ requestId: 'r', traceparent: span.traceparent }), { 'x-request-id': 'r', traceparent: span.traceparent });

  assert.equal(childSpan({ traceparent: '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-00' }).sampled, false);
  const fresh = childSpan({});
  assert.match(fresh.traceparent, /^00-[0-9a-f]{32}-[0-9a-f]{16}-01$/);
  assert.equal(fresh.parentSpanId, undefined);
});

test('tracing is off at a sample rate of 0 and follows the API decision otherwise', () => {
  const span = childSpan({ traceparent: '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01' });
  assert.equal(sampled(span, 0), false);
  assert.equal(sampled(span, 0.1, () => 0.99), true, 'sampled by the API: recorded whole');
  assert.equal(sampled({ ...span, sampled: false }, 1), false);
  assert.equal(sampled(childSpan({}), 0.1, () => 0.05), true);
  assert.equal(sampled(childSpan({}), 0.1, () => 0.5), false);
  assert.equal(loadConfig({ KAFKA_BROKERS: 'k:9092' }).sentry.tracesSampleRate, 0);
  assert.equal(loadConfig({ KAFKA_BROKERS: 'k:9092', SENTRY_TRACES_SAMPLE_RATE: '0.1' }).sentry.tracesSampleRate, 0.1);
  assert.equal(loadConfig({ KAFKA_BROKERS: 'k:9092', SENTRY_TRACES_SAMPLE_RATE: 'lots' }).sentry.tracesSampleRate, 0);
});

test('a sampled notification is sent to Sentry as a transaction in the API trace', async () => {
  const { fetch, calls } = fakeFetch([() => new Response('{}', { status: 200 })]);
  const reporter = sentryReporter({ dsn: 'https://abc@sentry.example/7', release: 'v1', environment: 'production', fetch, tracesSampleRate: 0.1 });
  const span = childSpan({ traceparent: '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01' });

  await reporter.transaction({ name: 'push.notification', op: 'queue.process', span, startMs: 1_000, endMs: 1_250, status: 'ok', tags: { request_id: 'req-1' } });

  assert.equal(calls.length, 1);
  const [, item, event] = String(calls[0]!.init.body).split('\n').map((l) => JSON.parse(l));
  assert.equal(item.type, 'transaction');
  assert.equal(event.contexts.trace.trace_id, '0af7651916cd43dd8448eb211c80319c');
  assert.equal(event.contexts.trace.parent_span_id, 'b7ad6b7169203331');
  assert.equal(event.contexts.trace.span_id, span.spanId);
  assert.equal(event.timestamp - event.start_timestamp, 0.25);
  assert.equal(event.tags.request_id, 'req-1');

  // Not sampled by the API: nothing sent.
  await reporter.transaction({ name: 'x', op: 'y', span: { ...span, sampled: false }, startMs: 0, endMs: 1, status: 'ok' });
  assert.equal(calls.length, 1);
});
