import assert from 'node:assert/strict';
import { test } from 'node:test';
import kafkaPackage from '@confluentinc/kafka-javascript';
import type { Config } from '../src/config.ts';
import { silentLogger } from '../src/log.ts';
import { startService } from '../src/service.ts';
import type { SendOutcome, Sender } from '../src/senders/types.ts';
import { notification } from './helpers.ts';

/*
 * Round trip through a real Kafka: a notification in, results out, and a
 * malformed message to the dead-letter topic. Runs where KAFKA_TEST_BROKERS
 * points at a broker (CI starts one); skipped elsewhere.
 */
const brokers = process.env.KAFKA_TEST_BROKERS;

test('notifications in, one result per phone out, bad messages set aside', { skip: !brokers, timeout: 90_000 }, async () => {
  const run = `t${Date.now()}`;
  const config: Config = {
    brokers: brokers!.split(','),
    clientId: `push-test-${run}`,
    groupId: `push-test-${run}`,
    notificationsTopic: `push.notifications.${run}`,
    resultsTopic: `push.results.${run}`,
    deadLetterTopic: `push.notifications.dead.${run}`,
    maxPerSecond: 0,
    partitions: 1,
    replicationFactor: 1,
    healthPort: 0,
    statusIntervalSeconds: 60,
    fcmCredentialsPath: '',
    hms: { appId: '', clientId: '', clientSecret: '' },
    apns: { keyPath: '', keyId: '', teamId: '', bundleId: 'com.hagobsarkissian.tastylife', production: true },
    apnsVoip: { enabled: false, customerBundleId: 'com.hagobsarkissian.tastylife', driverBundleId: 'com.tastylife.driver' },
    sentry: { dsn: '', release: 'test', environment: 'test', tracesSampleRate: 0 },
  };

  const sent: string[] = [];
  const sender = (name: string, outcome: SendOutcome): Sender => ({
    name,
    async send({ delivery }) {
      sent.push(`${name}:${delivery.token}`);
      return outcome;
    },
  });

  const service = await startService({
    config,
    senders: { fcm: sender('fcm', { status: 'delivered', reference: 'ok' }), hms: sender('hms', { status: 'unregistered', error: 'gone' }) },
    log: silentLogger,
    retryDelaysMs: [],
  });

  const kafka = new kafkaPackage.KafkaJS.Kafka({ kafkaJS: { brokers: config.brokers, logLevel: kafkaPackage.KafkaJS.logLevel.NOTHING } });
  const producer = kafka.producer();
  await producer.connect();
  await producer.send({
    topic: config.notificationsTopic,
    messages: [
      {
        key: 'user:1',
        value: JSON.stringify(notification()),
        headers: { 'x-request-id': 'req-from-api-1', traceparent: '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01' },
      },
      { key: 'user:2', value: '{broken', headers: { 'x-request-id': 'req-from-api-2' } },
    ],
  });

  const read = async (topic: string, count: number) => {
    const consumer = kafka.consumer({ kafkaJS: { groupId: `reader-${topic}`, fromBeginning: true } });
    await consumer.connect();
    await consumer.subscribe({ topics: [topic] });
    const got: Array<{ value: string; headers: Record<string, string> }> = [];
    await new Promise<void>((resolve, reject) => {
      const timer = setTimeout(() => reject(new Error(`timed out reading ${topic}`)), 60_000);
      void consumer.run({
        eachMessage: async ({ message }) => {
          const headers: Record<string, string> = {};
          for (const [k, v] of Object.entries(message.headers ?? {})) headers[k] = String(v);
          got.push({ value: message.value?.toString() ?? '', headers });
          if (got.length >= count) {
            clearTimeout(timer);
            resolve();
          }
        },
      });
    });
    await consumer.disconnect();
    return got;
  };

  try {
    const raw = await read(config.resultsTopic, 2);
    // The API's request id comes back on every result (audit G-73).
    for (const m of raw) {
      assert.equal(m.headers['x-request-id'], 'req-from-api-1');
      // The same trace; this service's own step as the parent (G-73).
      assert.match(m.headers.traceparent ?? '', /^00-0af7651916cd43dd8448eb211c80319c-[0-9a-f]{16}-01$/);
      assert.notEqual(m.headers.traceparent, '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01');
    }
    const results = raw.map((m) => JSON.parse(m.value));
    results.sort((a, b) => a.device_id - b.device_id);
    assert.deepEqual(results.map((r) => [r.device_id, r.status, r.notification_id]), [
      [1, 'delivered', 'n-1'],
      [2, 'unregistered', 'n-1'],
    ]);
    assert.deepEqual(sent.sort(), ['fcm:tok-ios', 'hms:tok-hw']);

    const dead = await read(config.deadLetterTopic, 1);
    assert.equal(dead[0]!.value, '{broken');
    assert.equal(dead[0]!.headers.reason, 'Not JSON.');
    assert.equal(dead[0]!.headers['x-request-id'], 'req-from-api-2');
    assert.equal(service.healthy(), true);
  } finally {
    await producer.disconnect();
    await service.stop();
  }
});
