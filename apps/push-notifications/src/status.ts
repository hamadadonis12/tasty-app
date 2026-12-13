import { hostname } from 'node:os';
import type { Config } from './config.ts';
import type { DeliveryResult, PushService } from './contract.ts';
import { FcmSender } from './senders/fcm.ts';
import { LogSender } from './senders/log.ts';
import type { Sender } from './senders/types.ts';

/**
 * What this service tells the API about itself (docs/events/push.status.v1).
 *
 * Written to push.results at start-up and then every minute, beside the
 * results, so the API's results reader (`php artisan push:results`) keeps the
 * latest one and the admin Push health page can say in plain words whether
 * the service is running and which providers have keys. Also served at
 * GET /status on the health port.
 *
 * Never carries a secret: only whether each provider is set up, the Firebase
 * project id (which is in every app build anyway) and Apple's environment.
 */
export interface StatusMessage {
  schema: 1;
  kind: 'status';
  instance: string;
  started_at: string;
  at: string;
  /** True while connected to Kafka and reading notifications. */
  reading: boolean;
  providers: {
    fcm: { configured: boolean; project_id: string | null };
    hms: { configured: boolean };
    apns: { configured: boolean; environment: 'production' | 'sandbox' };
    apns_voip: { configured: boolean };
  };
  /** Since this copy of the service started. */
  counts: { notifications: number; delivered: number; failed: number; unregistered: number; expired: number };
  last_notification_at: string | null;
  last_failure: { at: string; service: PushService; error: string } | null;
}

/** Which providers really send, read from the senders as built (before the rate limit wraps them). */
export function providersOf(config: Config, senders: Record<PushService, Sender>): StatusMessage['providers'] {
  const real = (s: Sender) => !(s instanceof LogSender);
  return {
    fcm: { configured: real(senders.fcm), project_id: senders.fcm instanceof FcmSender ? senders.fcm.projectId : null },
    hms: { configured: real(senders.hms) },
    apns: { configured: real(senders.apns), environment: config.apns.production ? 'production' : 'sandbox' },
    apns_voip: { configured: real(senders.apns_voip) },
  };
}

export class StatusBoard {
  readonly instance: string;
  private readonly providers: StatusMessage['providers'];
  private readonly now: () => number;
  private readonly startedAt: string;
  private readonly counts = { notifications: 0, delivered: 0, failed: 0, unregistered: 0, expired: 0 };
  private lastNotificationAt: string | null = null;
  private lastFailure: StatusMessage['last_failure'] = null;

  constructor(providers: StatusMessage['providers'], now: () => number = Date.now, instance: string = hostname()) {
    this.providers = providers;
    this.now = now;
    this.instance = instance;
    this.startedAt = new Date(this.now()).toISOString();
  }

  /** One notification handled, with each phone's result. */
  record(results: DeliveryResult[]): void {
    this.counts.notifications++;
    this.lastNotificationAt = new Date(this.now()).toISOString();
    for (const r of results) {
      this.counts[r.status]++;
      if (r.status === 'failed' && r.error) {
        this.lastFailure = { at: r.at, service: r.service, error: r.error.slice(0, 300) };
      }
    }
  }

  snapshot(reading: boolean): StatusMessage {
    return {
      schema: 1,
      kind: 'status',
      instance: this.instance.slice(0, 120),
      started_at: this.startedAt,
      at: new Date(this.now()).toISOString(),
      reading,
      providers: this.providers,
      counts: { ...this.counts },
      last_notification_at: this.lastNotificationAt,
      last_failure: this.lastFailure,
    };
  }
}
