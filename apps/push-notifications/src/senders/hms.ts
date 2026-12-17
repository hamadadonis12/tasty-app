import { isCallEnded, isDeliveryOffer, isIncomingCall, isOrderCard, notificationImage, OFFER_CHANNEL, safeFetch, secondsLeft, type Fetch, type PushMessage, type SendOutcome, type Sender } from './types.ts';

/**
 * Huawei Push Kit, for Huawei phones without Google services.
 *
 * Signs in with the app's OAuth client (AppGallery Connect > Project settings
 * > App information: the OAuth 2.0 client ID and secret) and sends with the
 * app id. Huawei answers HTTP 200 with its own result code in the body.
 */
export interface HmsCredentials {
  appId: string;
  clientId: string;
  clientSecret: string;
}

const TOKEN_URL = 'https://oauth-login.cloud.huawei.com/oauth2/v3/token';

/** Huawei's result codes. */
const SUCCESS = '80000000';
const INVALID_TOKENS = '80300007';
const SOME_INVALID = '80100000';
const AUTH_FAILED = new Set(['80200001', '80200003']);
const BUSY = new Set(['81000001', '80300010']);

export class HmsSender implements Sender {
  readonly name = 'hms';
  private accessToken: { value: string; expiresAt: number } | null = null;

  private readonly credentials: HmsCredentials;
  private readonly fetchImpl: Fetch;
  private readonly now: () => number;

  constructor(credentials: HmsCredentials, fetchImpl: Fetch = fetch, now: () => number = Date.now) {
    this.credentials = credentials;
    this.fetchImpl = fetchImpl;
    this.now = now;
  }

  async send({ delivery, data, expiresAt }: PushMessage): Promise<SendOutcome> {
    /*
     * A delivery offer (RM-47) goes on the Driver app's offers channel, which
     * rings and vibrates at high importance, and expires with the offer.
     * Huawei phones display it themselves: Push Kit only wakes an app for
     * data messages it has approved, so the app cannot build it as it does
     * on other Android phones.
     */
    const offer = isDeliveryOffer(data);
    /*
     * An in-app call (docs/ops/in-app-calls.md): a ringing call is shown by
     * Huawei like an offer, at high importance, and expires with the
     * ringing; tapping it opens the app on the call. One that stopped
     * ringing is a data message only.
     */
    const ringing = isIncomingCall(data);
    // A silent order card update is a data message only too (docs/ops/live-updates.md).
    const stopped = isCallEnded(data) || isOrderCard(data);
    const ttl = offer || ringing || stopped ? secondsLeft(expiresAt, this.now()) : null;

    let token: string;
    try {
      token = await this.token();
    } catch (e) {
      return { status: 'retry', error: `Huawei sign-in: ${(e as Error).message}` };
    }

    const res = await safeFetch(
      this.fetchImpl,
      `https://push-api.cloud.huawei.com/v1/${encodeURIComponent(this.credentials.appId)}/messages:send`,
      {
        method: 'POST',
        headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json;charset=utf-8' },
        body: JSON.stringify({
          validate_only: false,
          message: stopped ? {
            data: JSON.stringify(data),
            android: { urgency: 'HIGH', ...(ttl === null ? {} : { ttl: `${ttl}s` }) },
            token: [delivery.token],
          } : {
            data: JSON.stringify(data),
            notification: { title: delivery.title, body: delivery.body },
            android: {
              urgency: 'HIGH',
              ...(ttl === null ? {} : { ttl: `${ttl}s` }),
              notification: {
                title: delivery.title,
                body: delivery.body,
                default_sound: true,
                ...(notificationImage(data) ? { image: notificationImage(data) } : {}),
                // Opens the app.
                click_action: { type: 3 },
                ...(offer ? { channel_id: OFFER_CHANNEL, use_default_vibrate: true, visibility: 'PUBLIC' } : {}),
                ...(ringing ? { use_default_vibrate: true, visibility: 'PUBLIC' } : {}),
              },
            },
            token: [delivery.token],
          },
        }),
      },
      10_000,
    );

    if ('networkError' in res) return { status: 'retry', error: res.networkError };

    const json = (await res.json().catch(() => ({}))) as { code?: string; msg?: string; requestId?: string };
    const error = `HTTP ${res.status} ${json.code ?? ''} ${json.msg ?? ''}`.trim();

    if (res.status === 401 || (json.code && AUTH_FAILED.has(json.code))) {
      this.accessToken = null;
      return { status: 'retry', error };
    }
    if (res.status === 429 || res.status >= 500 || (json.code && BUSY.has(json.code))) {
      return { status: 'retry', error };
    }
    if (json.code === SUCCESS) return { status: 'delivered', reference: json.requestId ?? null };
    // One token per request: "some invalid" means this one.
    if (json.code === INVALID_TOKENS || json.code === SOME_INVALID) return { status: 'unregistered', error };

    return { status: 'failed', error };
  }

  private async token(): Promise<string> {
    if (this.accessToken && this.accessToken.expiresAt > this.now() + 60_000) return this.accessToken.value;

    const res = await this.fetchImpl(TOKEN_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({
        grant_type: 'client_credentials',
        client_id: this.credentials.clientId,
        client_secret: this.credentials.clientSecret,
      }),
      signal: AbortSignal.timeout(10_000),
    });
    const json = (await res.json().catch(() => ({}))) as { access_token?: string; expires_in?: number };
    if (!res.ok || typeof json.access_token !== 'string') throw new Error(`HTTP ${res.status}`);

    this.accessToken = { value: json.access_token, expiresAt: this.now() + (json.expires_in ?? 3600) * 1000 };
    return json.access_token;
  }
}
