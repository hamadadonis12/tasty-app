import kafkaPackage from '@confluentinc/kafka-javascript';
import type { KafkaJS as KafkaTypes } from '@confluentinc/kafka-javascript';
import { InvalidMessage, parseNotification } from './contract.ts';
import { deliver, type DeliverOptions } from './deliver.ts';
import type { Config } from './config.ts';
import { withContext, type Logger } from './log.ts';
import { noReporter, type ErrorReporter } from './sentry.ts';
import { childSpan, readTrace, traceHeaders } from './trace.ts';
import type { PushService } from './contract.ts';
import type { Sender } from './senders/types.ts';
import type { StatusBoard } from './status.ts';

const { Kafka } = kafkaPackage.KafkaJS;

export interface RunningService {
  /** True while connected and reading. The health check reports it. */
  healthy(): boolean;
  stop(): Promise<void>;
}

export interface ServiceOptions {
  config: Config;
  senders: DeliverOptions['senders'];
  log: Logger;
  retryDelaysMs?: number[];
  /** Sentry, when SENTRY_DSN is set. */
  reporter?: ErrorReporter;
  /**
   * What the service says about itself. Written to the results topic at
   * start and every config.statusIntervalSeconds, so the API's Push health
   * page knows it is running and which providers have keys.
   */
  status?: StatusBoard;
}

/**
 * Reads push.notifications, sends, and writes one result per phone to
 * push.results.
 *
 * At least once: a message's offset is committed only after its results are
 * written, so a crash part-way sends that notification again rather than
 * losing it. A message that cannot be read at all goes to the dead-letter
 * topic with the reason, and reading carries on.
 */
export async function startService({ config, senders, log, retryDelaysMs, reporter = noReporter, status }: ServiceOptions): Promise<RunningService> {
  const kafka = new Kafka({ kafkaJS: { clientId: config.clientId, brokers: config.brokers, logLevel: kafkaPackage.KafkaJS.logLevel.WARN } });

  await ensureTopics(kafka, config, log);

  const producer = kafka.producer({ kafkaJS: { acks: -1, idempotent: true } });
  await producer.connect();

  const consumer = kafka.consumer({ kafkaJS: { groupId: config.groupId, fromBeginning: true, autoCommit: false } });
  await consumer.connect();
  await consumer.subscribe({ topics: [config.notificationsTopic] });

  let running = true;
  let crashed = false;

  await consumer.run({
    eachMessage: async ({ topic, partition, message }: KafkaTypes.EachMessagePayload) => {
      const commit = () =>
        consumer.commitOffsets([{ topic, partition, offset: (BigInt(message.offset) + 1n).toString() }]);

      // The API request behind this notification (audit G-73): on every log
      // line about it, and on every message written for it.
      const trace = readTrace(message.headers as Record<string, unknown> | undefined);
      // This service's own step in the trace (G-73): its id goes on the
      // results, and a sampled one is recorded in Sentry when tracing is on.
      const span = childSpan(trace);
      const startMs = Date.now();
      const mlog = withContext(log, { request_id: trace.requestId, trace_id: span.traceId });
      const headers = traceHeaders({ ...trace, traceparent: span.traceparent });

      let notification;
      try {
        notification = parseNotification(message.value);
      } catch (e) {
        const reason = e instanceof InvalidMessage ? e.message : String(e);
        mlog.error('unreadable notification sent to the dead-letter topic', { partition, offset: message.offset, reason });
        void reporter.capture(new Error(`Unreadable notification: ${reason}`), { request_id: trace.requestId, partition, offset: message.offset });
        await producer.send({
          topic: config.deadLetterTopic,
          messages: [{ key: message.key ?? null, value: message.value ?? null, headers: { ...headers, reason, source_offset: `${partition}:${message.offset}` } }],
        });
        await commit();
        void reporter.transaction({ name: 'push.notification', op: 'queue.process', span, startMs, endMs: Date.now(), status: 'internal_error', tags: { request_id: trace.requestId } });
        return;
      }

      const results = await deliver(notification, { senders, log: withContext(mlog, { notification_id: notification.id }), retryDelaysMs });
      status?.record(results);

      if (results.length > 0) {
        await producer.send({
          topic: config.resultsTopic,
          messages: results.map((r) => ({ key: String(r.device_id), value: JSON.stringify(r), headers })),
        });
      }
      await commit();

      void reporter.transaction({
        name: 'push.notification',
        op: 'queue.process',
        span,
        startMs,
        endMs: Date.now(),
        status: 'ok',
        tags: { request_id: trace.requestId, app: notification.app, notification_id: notification.id },
      });

      const count = (s: string) => results.filter((r) => r.status === s).length;
      mlog.info('notification handled', {
        notification_id: notification.id,
        app: notification.app,
        delivered: count('delivered'),
        unregistered: count('unregistered'),
        failed: count('failed'),
        expired: count('expired'),
      });
    },
  }).catch((e: unknown) => {
    crashed = true;
    log.error('consumer stopped', { error: e instanceof Error ? e.message : String(e) });
    void reporter.capture(e);
  });

  log.info('push notification service started', { brokers: config.brokers, topic: config.notificationsTopic, group: config.groupId });

  // Tell the API we are here, and again every minute. A status that cannot
  // be written is logged and tried at the next tick; it never stops sending.
  const announce = async () => {
    if (!status) return;
    const message = status.snapshot(running && !crashed);
    try {
      await producer.send({ topic: config.resultsTopic, messages: [{ key: `status:${message.instance}`, value: JSON.stringify(message) }] });
    } catch (e) {
      log.warn('status not written', { error: e instanceof Error ? e.message : String(e) });
    }
  };
  await announce();
  const ticker = status ? setInterval(() => void announce(), config.statusIntervalSeconds * 1000) : null;
  ticker?.unref();

  return {
    healthy: () => running && !crashed,
    async stop() {
      if (ticker) clearInterval(ticker);
      running = false;
      // The last word: no longer reading.
      await announce();
      await consumer.disconnect().catch(() => {});
      await producer.disconnect().catch(() => {});
    },
  };
}

/** Creates the three topics if the cluster does not have them yet. */
async function ensureTopics(kafka: InstanceType<typeof Kafka>, config: Config, log: Logger): Promise<void> {
  const admin = kafka.admin();
  await admin.connect();
  try {
    const existing = new Set(await admin.listTopics());
    const missing = [config.notificationsTopic, config.resultsTopic, config.deadLetterTopic].filter((t) => !existing.has(t));
    if (missing.length > 0) {
      await admin.createTopics({
        topics: missing.map((topic) => ({ topic, numPartitions: config.partitions, replicationFactor: config.replicationFactor })),
      });
      log.info('created topics', { topics: missing });
    }
  } finally {
    await admin.disconnect();
  }
}
