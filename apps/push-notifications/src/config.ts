import { readFileSync } from 'node:fs';
import { ApnsSender } from './senders/apns.ts';
import { ApnsVoipSender } from './senders/apns_voip.ts';
import { FcmSender, type ServiceAccount } from './senders/fcm.ts';
import { HmsSender } from './senders/hms.ts';
import { LogSender } from './senders/log.ts';
import type { Sender } from './senders/types.ts';
import type { PushService } from './contract.ts';
import type { Logger } from './log.ts';

export interface Config {
  brokers: string[];
  clientId: string;
  groupId: string;
  notificationsTopic: string;
  resultsTopic: string;
  deadLetterTopic: string;
  partitions: number;
  replicationFactor: number;
  healthPort: number;
  /** How often the service tells the API it is running (a status message on the results topic), in seconds. */
  statusIntervalSeconds: number;
  /** Pushes per second per provider (Firebase, Huawei); 0 for no limit. */
  maxPerSecond: number;
  fcmCredentialsPath: string;
  hms: { appId: string; clientId: string; clientSecret: string };
  /** iPhone Live Activities, straight to Apple with a token key (.p8). Off when the key path is empty. */
  apns: { keyPath: string; keyId: string; teamId: string; bundleId: string; production: boolean };
  /**
   * In-app calls ringing on iPhones (Apple PushKit), with the same key as
   * Live Activities (docs/ops/in-app-calls.md). Off unless enabled: each app
   * needs the Push Notifications and Voice over IP capabilities first.
   */
  apnsVoip: { enabled: boolean; customerBundleId: string; driverBundleId: string };
  /** Error reports; off when empty. */
  sentry: { dsn: string; release: string; environment: string; tracesSampleRate: number };
}

/** A number from 0 to 1; anything else is 0 (off). */
const sampleRate = (value: string | undefined): number => {
  const n = Number(value?.trim() || 0);
  return Number.isFinite(n) && n > 0 ? Math.min(1, n) : 0;
};

const required = (env: NodeJS.ProcessEnv, name: string): string => {
  const v = env[name]?.trim();
  if (!v) throw new Error(`${name} is required.`);
  return v;
};

export function loadConfig(env: NodeJS.ProcessEnv = process.env): Config {
  return {
    brokers: required(env, 'KAFKA_BROKERS').split(',').map((b) => b.trim()).filter(Boolean),
    clientId: env.KAFKA_CLIENT_ID?.trim() || 'push-notifications',
    groupId: env.KAFKA_GROUP_ID?.trim() || 'push-notifications',
    notificationsTopic: env.PUSH_TOPIC?.trim() || 'push.notifications',
    resultsTopic: env.PUSH_RESULTS_TOPIC?.trim() || 'push.results',
    deadLetterTopic: env.PUSH_DEAD_LETTER_TOPIC?.trim() || 'push.notifications.dead',
    partitions: Number(env.KAFKA_PARTITIONS || 3),
    replicationFactor: Number(env.KAFKA_REPLICATION_FACTOR || 1),
    healthPort: Number(env.HEALTH_PORT || 8090),
    statusIntervalSeconds: Math.max(10, Number(env.PUSH_STATUS_INTERVAL_SECONDS || 60) || 60),
    maxPerSecond: Math.max(0, Number(env.PUSH_MAX_PER_SECOND ?? 300) || 0),
    fcmCredentialsPath: env.FCM_CREDENTIALS?.trim() || '',
    hms: {
      appId: env.HMS_APP_ID?.trim() || '',
      clientId: env.HMS_CLIENT_ID?.trim() || '',
      clientSecret: env.HMS_CLIENT_SECRET?.trim() || '',
    },
    apns: {
      keyPath: env.APNS_KEY_PATH?.trim() || '',
      keyId: env.APNS_KEY_ID?.trim() || '',
      teamId: env.APNS_TEAM_ID?.trim() || '',
      // The Customer app's iPhone bundle id: the Live Activity topic is
      // "<bundle id>.push-type.liveactivity". APNS_BUNDLE_ID is the old name.
      bundleId: customerBundleId(env),
      // The sandbox only for development builds run from Xcode.
      production: (env.APNS_ENVIRONMENT?.trim() || 'production') !== 'sandbox',
    },
    apnsVoip: {
      enabled: (env.APNS_VOIP_ENABLED?.trim() || 'false').toLowerCase() === 'true',
      customerBundleId: env.APNS_VOIP_CUSTOMER_BUNDLE_ID?.trim() || customerBundleId(env),
      driverBundleId: env.APNS_VOIP_DRIVER_BUNDLE_ID?.trim() || 'com.tastylife.driver',
    },
    sentry: {
      dsn: env.SENTRY_DSN?.trim() || '',
      release: env.SENTRY_RELEASE?.trim() || env.APP_VERSION?.trim() || 'unknown',
      environment: env.SENTRY_ENVIRONMENT?.trim() || 'production',
      // Performance tracing (G-73): off at 0; production suggests 0.1.
      tracesSampleRate: sampleRate(env.SENTRY_TRACES_SAMPLE_RATE),
    },
  };
}

/**
 * The Customer app's iPhone bundle id (it differs from the Android one,
 * com.tastylife.customer). Must match the app as signed on the Mac, or Apple
 * refuses every Live Activity update with "DeviceTokenNotForTopic".
 */
export const DEFAULT_CUSTOMER_BUNDLE_ID = 'com.hagobsarkissian.tastylife';

function customerBundleId(env: NodeJS.ProcessEnv): string {
  return env.APNS_CUSTOMER_BUNDLE_ID?.trim() || env.APNS_BUNDLE_ID?.trim() || DEFAULT_CUSTOMER_BUNDLE_ID;
}

/**
 * The real provider where its keys are set; otherwise a stand-in that logs,
 * and a warning at start-up saying which one is missing.
 */
export function buildSenders(config: Config, log: Logger): Record<PushService, Sender> {
  let fcm: Sender = new LogSender('fcm', log);
  if (config.fcmCredentialsPath) {
    const account: unknown = JSON.parse(readFileSync(config.fcmCredentialsPath, 'utf8'));
    if (!FcmSender.isServiceAccount(account)) throw new Error('FCM_CREDENTIALS is not a Firebase service-account file.');
    fcm = new FcmSender(account as ServiceAccount);
  } else {
    log.error('FCM_CREDENTIALS not set: iPhone and Android notifications are NOT sent; each is reported failed (not_configured) and shows on the admin Push health page.');
  }

  let hms: Sender = new LogSender('hms', log);
  const { appId, clientId, clientSecret } = config.hms;
  if (appId && clientId && clientSecret) {
    hms = new HmsSender({ appId, clientId, clientSecret });
  } else {
    log.warn('HMS_APP_ID / HMS_CLIENT_ID / HMS_CLIENT_SECRET not set: Huawei notifications are not sent; each is reported failed (not_configured).');
  }

  let apns: Sender = new LogSender('apns', log);
  const a = config.apns;
  if (a.keyPath && a.keyId && a.teamId) {
    apns = new ApnsSender({ privateKey: readFileSync(a.keyPath, 'utf8'), keyId: a.keyId, teamId: a.teamId, bundleId: a.bundleId, production: a.production });
  } else {
    log.warn('APNS_KEY_PATH / APNS_KEY_ID / APNS_TEAM_ID not set: iPhone Live Activity updates are not sent; each is reported failed (not_configured).');
  }

  let apnsVoip: Sender = new LogSender('apns_voip', log);
  const v = config.apnsVoip;
  if (v.enabled && a.keyPath && a.keyId && a.teamId) {
    apnsVoip = new ApnsVoipSender({
      privateKey: readFileSync(a.keyPath, 'utf8'),
      keyId: a.keyId,
      teamId: a.teamId,
      bundleIds: { customer: v.customerBundleId, driver: v.driverBundleId },
      production: a.production,
    });
  } else {
    log.warn('APNS_VOIP_ENABLED and the APNs key not set: iPhone call rings (PushKit) are logged, not sent; iPhones get an ordinary alert instead.');
  }

  return { fcm, hms, apns, apns_voip: apnsVoip };
}
