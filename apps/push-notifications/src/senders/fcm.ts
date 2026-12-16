import { createSign } from 'node:crypto';
import { isCallEnded, isDeliveryOffer, isIncomingCall, isOrderCard, isOrderChanged, notificationImage, safeFetch, secondsLeft, type Fetch, type PushMessage, type SendOutcome, type Sender } from './types.ts';

/**
 * Firebase Cloud Messaging, HTTP v1. Sends to iPhones (through Apple's
 * service, configured in the Firebase project) and Android phones with
 * Google services.
 *
 * Signs in as a Google service account: a JWT signed with the account's key
 * is exchanged for an access token, kept until shortly before it expires.
 */
export interface ServiceAccount {
  project_id: string;
  client_email: string;
  private_key: string;
  token_uri?: string;
}

const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

export class FcmSender implements Sender {
  readonly name = 'fcm';
  private accessToken: { value: string; expiresAt: number } | null = null;

  private readonly account: ServiceAccount;
  private readonly fetchImpl: Fetch;
  private readonly now: () => number;

  constructor(account: ServiceAccount, fetchImpl: Fetch = fetch, now: () => number = Date.now) {
    this.account = account;
    this.fetchImpl = fetchImpl;
    this.now = now;
  }

  /** The Firebase project this service sends for (not a secret): shown on the Push health page. */
  get projectId(): string {
    return this.account.project_id;
  }

  static isServiceAccount(value: unknown): value is ServiceAccount {
    const v = value as Record<string, unknown> | null;
    return !!v && typeof v.project_id === 'string' && typeof v.client_email === 'string' && typeof v.private_key === 'string';
  }

  async send(push: PushMessage): Promise<SendOutcome> {
    let token: string;
    try {
      token = await this.token();
    } catch (e) {
      return { status: 'retry', error: `Google sign-in: ${(e as Error).message}` };
    }

    const res = await safeFetch(
      this.fetchImpl,
      `https://fcm.googleapis.com/v1/projects/${this.account.project_id}/messages:send`,
      {
        method: 'POST',
        headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
        body: JSON.stringify({ message: this.message(push) }),
      },
      10_000,
    );

    if ('networkError' in res) return { status: 'retry', error: res.networkError };

    if (res.ok) {
      const json = (await res.json().catch(() => ({}))) as { name?: string };
      return { status: 'delivered', reference: json.name ?? null };
    }

    const json = (await res.json().catch(() => ({}))) as {
      error?: { status?: string; message?: string; details?: Array<{ '@type'?: string; errorCode?: string }> };
    };
    const fcmCode = json.error?.details?.find((d) => d['@type']?.endsWith('FcmError'))?.errorCode ?? '';
    const error = `HTTP ${res.status} ${fcmCode || json.error?.status || ''} ${json.error?.message ?? ''}`.trim();

    // The token does not belong to the Firebase project this service signs
    // in to. With a correct setup that does not happen; it is what every
    // send says when FCM_CREDENTIALS points at the wrong project. Reporting
    // it as "unregistered" made the API forget every phone's token (review
    // F9), so it is a failure to fix in the configuration, not a dead token.
    if (fcmCode === 'SENDER_ID_MISMATCH') {
      return { status: 'failed', error: `sender_id_mismatch: check FCM_CREDENTIALS (${error})` };
    }
    // Apple refused Firebase: the Apple key (.p8) is missing or wrong in
    // Firebase > Project settings > Cloud Messaging for this iPhone app. FCM
    // answers HTTP 401 for it, which used to be read as our own Google
    // sign-in expiring: the access token was thrown away and the send tried
    // three times, then reported as a bare "HTTP 401". Nothing we retry can
    // fix it, and the token is fine, so it is a plain failure with a reason
    // the Push health page can explain.
    if (fcmCode === 'THIRD_PARTY_AUTH_ERROR') {
      return { status: 'failed', error: `apns_auth_error: Apple refused Firebase; upload the Apple key (.p8) in Firebase Cloud Messaging for this iPhone app (${error})` };
    }
    // The token is gone. FCM v1 says so with the UNREGISTERED error code
    // (on an HTTP 404). A bare 404 without it is not about the token - a
    // wrong or deleted project_id answers 404 to every send - so it is not
    // a reason to forget tokens (PR #50 review 2).
    if (fcmCode === 'UNREGISTERED') {
      return { status: 'unregistered', error };
    }
    // INVALID_ARGUMENT about the registration token: a token that is not a
    // token at all will never work either. Any other INVALID_ARGUMENT is
    // our request's fault and is a plain failure below.
    if (res.status === 400 && (fcmCode === 'INVALID_ARGUMENT' || json.error?.status === 'INVALID_ARGUMENT') && /registration token/i.test(json.error?.message ?? '')) {
      return { status: 'unregistered', error };
    }
    if (res.status === 401) {
      this.accessToken = null;
      return { status: 'retry', error };
    }
    if (res.status === 429 || res.status >= 500 || fcmCode === 'UNAVAILABLE' || fcmCode === 'INTERNAL' || fcmCode === 'QUOTA_EXCEEDED') {
      return { status: 'retry', error };
    }
    return { status: 'failed', error };
  }

  /**
   * The FCM message for one phone.
   *
   * A delivery offer (RM-47) is sent so that it cannot be missed:
   * - Android gets data only, at high priority, with the title and body in
   *   the data. The Driver app builds the notification itself
   *   (OfferAlerts.kt) on its offers channel: it rings until answered and
   *   opens full screen where Android allows, which a notification Firebase
   *   displays cannot do.
   * - iPhones get a time-sensitive alert with sound, which comes through a
   *   Focus mode.
   * Both expire with the offer: an offer arriving after it has gone is noise.
   */
  private message({ delivery, data, expiresAt }: PushMessage): Record<string, unknown> {
    /*
     * An in-app call stopped ringing (docs/ops/in-app-calls.md): silent, so
     * the app, woken, takes its incoming call screen down. Never shown.
     */
    if (isCallEnded(data) || isOrderCard(data)) {
      const ttl = secondsLeft(expiresAt, this.now());
      return {
        token: delivery.token,
        data,
        android: { priority: 'high', ...(ttl === null ? {} : { ttl: `${ttl}s` }) },
        apns: { headers: { 'apns-priority': '5', 'apns-push-type': 'background' }, payload: { aps: { 'content-available': 1 } } },
      };
    }

    // A ringing call is sent like an offer, below: Android data only at high
    // priority (the app shows a full-screen incoming call), an iPhone
    // without a PushKit token a time-sensitive alert; both expire with the
    // ringing.
    if (!isDeliveryOffer(data) && !isIncomingCall(data)) {
      // A campaign's picture: FCM shows it on Android, and on iPhones through
      // a notification service extension (mutable-content).
      const image = notificationImage(data);
      // An order's new status also wakes a closed iPhone app for a moment,
      // so the home screen widget follows (AppDelegate.swift,
      // docs/ops/live-updates.md).
      const wake = isOrderChanged(data) ? { 'content-available': 1 } : {};
      return {
        token: delivery.token,
        notification: { title: delivery.title, body: delivery.body, ...(image ? { image } : {}) },
        data,
        android: { priority: 'high', notification: { sound: 'default' } },
        apns: image
          ? { headers: { 'apns-priority': '10' }, payload: { aps: { sound: 'default', 'mutable-content': 1, ...wake } }, fcm_options: { image } }
          : { headers: { 'apns-priority': '10' }, payload: { aps: { sound: 'default', ...wake } } },
      };
    }

    const ttl = secondsLeft(expiresAt, this.now());

    return {
      token: delivery.token,
      data: { ...data, title: delivery.title, body: delivery.body, ...(ttl === null ? {} : { ttl_seconds: String(ttl) }) },
      android: { priority: 'high', ...(ttl === null ? {} : { ttl: `${ttl}s` }) },
      apns: {
        headers: {
          'apns-priority': '10',
          'apns-push-type': 'alert',
          ...(ttl === null ? {} : { 'apns-expiration': String(Math.floor(this.now() / 1000) + ttl) }),
        },
        payload: {
          aps: {
            alert: { title: delivery.title, body: delivery.body },
            sound: 'default',
            'interruption-level': 'time-sensitive',
          },
        },
      },
    };
  }

  private async token(): Promise<string> {
    if (this.accessToken && this.accessToken.expiresAt > this.now() + 60_000) return this.accessToken.value;

    const tokenUri = this.account.token_uri ?? 'https://oauth2.googleapis.com/token';
    const res = await this.fetchImpl(tokenUri, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({
        grant_type: 'urn:ietf:params:oauth:grant-type:jwt-bearer',
        assertion: this.assertion(tokenUri),
      }),
      signal: AbortSignal.timeout(10_000),
    });
    const json = (await res.json().catch(() => ({}))) as { access_token?: string; expires_in?: number };
    if (!res.ok || typeof json.access_token !== 'string') throw new Error(`HTTP ${res.status}`);

    this.accessToken = { value: json.access_token, expiresAt: this.now() + (json.expires_in ?? 3600) * 1000 };
    return json.access_token;
  }

  private assertion(audience: string): string {
    const now = Math.floor(this.now() / 1000);
    const encode = (o: object) => Buffer.from(JSON.stringify(o)).toString('base64url');
    const unsigned = `${encode({ alg: 'RS256', typ: 'JWT' })}.${encode({
      iss: this.account.client_email,
      scope: SCOPE,
      aud: audience,
      iat: now,
      exp: now + 3600,
    })}`;
    const signature = createSign('RSA-SHA256').update(unsigned).sign(this.account.private_key).toString('base64url');
    return `${unsigned}.${signature}`;
  }
}
