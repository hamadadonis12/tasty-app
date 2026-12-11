import { SCHEMA, type DeliveryResult, type Notification, type PushService } from './contract.ts';
import type { Logger } from './log.ts';
import type { SendOutcome, Sender } from './senders/types.ts';

export interface DeliverOptions {
  /**
   * apns and apns_voip are optional: without them, Live Activity updates and
   * iPhone call rings fail with a reason.
   */
  senders: Record<Exclude<PushService, 'apns' | 'apns_voip'>, Sender> & { apns?: Sender; apns_voip?: Sender };
  log: Logger;
  /** Waits between attempts on a passing problem. Three attempts in all. */
  retryDelaysMs?: number[];
  now?: () => number;
  sleep?: (ms: number) => Promise<void>;
}

const defaultSleep = (ms: number) => new Promise<void>((r) => setTimeout(r, ms));

/**
 * Sends one notification to each of its phones, all at once, and says what
 * happened on each. Never throws for a provider's answer: every phone ends
 * with a result, so one bad phone does not hold up the rest.
 */
export async function deliver(notification: Notification, options: DeliverOptions): Promise<DeliveryResult[]> {
  const now = options.now ?? Date.now;
  const sleep = options.sleep ?? defaultSleep;
  const delays = options.retryDelaysMs ?? [1_000, 4_000];

  const result = (d: Notification['deliveries'][number], status: DeliveryResult['status'], attempts: number, reference: string | null, error: string | null): DeliveryResult => ({
    schema: SCHEMA,
    notification_id: notification.id,
    device_id: d.device_id,
    token: d.token,
    service: d.service,
    status,
    reference,
    error,
    attempts,
    at: new Date(now()).toISOString(),
  });

  // A late "your driver is outside" is worse than none.
  if (Date.parse(notification.expires_at) <= now()) {
    options.log.warn('notification expired before sending', { notification_id: notification.id });
    return notification.deliveries.map((d) => result(d, 'expired', 0, null, 'Expired before it could be sent.'));
  }

  return Promise.all(
    notification.deliveries.map(async (d) => {
      const sender: Sender = options.senders[d.service] ?? {
        name: d.service,
        send: async () => ({ status: 'failed', error: `No sender for ${d.service}.` }),
      };
      let outcome: SendOutcome = { status: 'retry', error: 'Not attempted.' };
      let attempts = 0;

      for (let i = 0; i <= delays.length; i++) {
        attempts++;
        try {
          outcome = await sender.send({ delivery: d, app: notification.app, data: notification.data, expiresAt: notification.expires_at });
        } catch (e) {
          outcome = { status: 'retry', error: e instanceof Error ? e.message : String(e) };
        }
        if (outcome.status !== 'retry') break;
        if (i < delays.length) await sleep(delays[i]!);
      }

      switch (outcome.status) {
        case 'delivered':
          return result(d, 'delivered', attempts, outcome.reference, null);
        case 'unregistered':
          return result(d, 'unregistered', attempts, null, outcome.error);
        default:
          options.log.warn('push failed', {
            notification_id: notification.id,
            device_id: d.device_id,
            provider: sender.name,
            attempts,
            error: outcome.error,
          });
          return result(d, 'failed', attempts, null, outcome.error);
      }
    }),
  );
}
