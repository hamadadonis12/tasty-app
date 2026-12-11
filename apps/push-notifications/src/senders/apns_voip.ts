import { APNS_TOKEN_LIFETIME_MS, http2Post, providerToken, type Http2Post, type Http2Response } from './apns.ts';
import { isIncomingCall, secondsLeft, type PushMessage, type SendOutcome, type Sender } from './types.ts';

/**
 * Apple PushKit ("VoIP") pushes, for in-app calls between a customer and
 * their driver (docs/ops/in-app-calls.md).
 *
 * A PushKit push wakes the app even when it is closed, and the app must at
 * once show the incoming call screen (CallKit, through the
 * flutter_callkit_incoming plugin in AppDelegate.swift). Apple stops
 * delivering them to an app that receives one and shows no call, so this
 * sender refuses everything but "call.incoming"; a call that stopped ringing
 * is told through Firebase instead.
 *
 * Signed in with the same token key (.p8) as Live Activities. Each app has
 * its own bundle id, and the topic is "<bundle id>.voip". Off unless
 * APNS_VOIP_ENABLED is true and the key is set.
 */
export interface ApnsVoipSettings {
  privateKey: string;
  keyId: string;
  teamId: string;
  /** Bundle id of each app. */
  bundleIds: { customer: string; driver: string };
  production: boolean;
}

export class ApnsVoipSender implements Sender {
  readonly name = 'apns_voip';
  private jwt: { value: string; madeAt: number } | null = null;

  private readonly settings: ApnsVoipSettings;
  private readonly post: Http2Post;
  private readonly now: () => number;

  constructor(settings: ApnsVoipSettings, post: Http2Post = http2Post(), now: () => number = Date.now) {
    this.settings = settings;
    this.post = post;
    this.now = now;
  }

  async send(push: PushMessage): Promise<SendOutcome> {
    if (!isIncomingCall(push.data)) {
      return { status: 'failed', error: 'apns_voip carries incoming calls only; Apple requires every PushKit push to show a call.' };
    }
    if (push.app !== 'customer' && push.app !== 'driver') {
      return { status: 'failed', error: 'A call push needs the app it is for.' };
    }
    const callId = push.data.call_id ?? '';
    if (!/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(callId)) {
      return { status: 'failed', error: 'A call push needs the call id (a UUID: CallKit names the call by it).' };
    }

    let token: string;
    try {
      token = this.token();
    } catch (e) {
      return { status: 'failed', error: `APNs key: ${(e as Error).message}` };
    }

    const ttl = secondsLeft(push.expiresAt, this.now());
    const headers: Record<string, string> = {
      authorization: `bearer ${token}`,
      'apns-push-type': 'voip',
      'apns-topic': `${this.settings.bundleIds[push.app]}.voip`,
      'apns-priority': '10',
      'apns-collapse-id': callId.slice(0, 64),
      'content-type': 'application/json',
      // A ring that arrives after the ringing stopped is worse than none: 0
      // tells Apple to try once and never store it.
      'apns-expiration': ttl === null ? '0' : String(Math.floor(this.now() / 1000) + ttl),
    };

    let res: Http2Response;
    try {
      res = await this.post({
        authority: this.settings.production ? 'https://api.push.apple.com' : 'https://api.sandbox.push.apple.com',
        path: `/3/device/${encodeURIComponent(push.delivery.token)}`,
        headers,
        body: JSON.stringify(ApnsVoipSender.payload(push)),
        timeoutMs: 10_000,
      });
    } catch (e) {
      return { status: 'retry', error: e instanceof Error ? e.message : String(e) };
    }

    if (res.status === 200) return { status: 'delivered', reference: res.headers['apns-id'] ?? null };

    let reason = '';
    try {
      reason = String((JSON.parse(res.body) as { reason?: unknown }).reason ?? '');
    } catch {
      reason = '';
    }
    const error = `HTTP ${res.status} ${reason}`.trim();

    // The phone's call push token is gone (app removed, token replaced).
    if (res.status === 410 || reason === 'BadDeviceToken' || reason === 'Unregistered') {
      return { status: 'unregistered', error };
    }
    if (reason === 'ExpiredProviderToken') {
      this.jwt = null;
      return { status: 'retry', error };
    }
    if (res.status === 429 || res.status >= 500) return { status: 'retry', error };

    return { status: 'failed', error };
  }

  /**
   * What AppDelegate.swift reads to show the call: id (the call's UUID),
   * nameCaller (a first name), handle (never a number: the order reference),
   * and the call's details for the app.
   */
  static payload({ delivery, data }: PushMessage): Record<string, unknown> {
    return {
      aps: {},
      id: data.call_id,
      nameCaller: data.caller_name || delivery.title,
      handle: data.order_reference ?? '',
      isVideo: false,
      call_id: data.call_id,
      caller: data.caller ?? '',
      order_reference: data.order_reference ?? '',
    };
  }

  private token(): string {
    const now = this.now();
    if (this.jwt && now - this.jwt.madeAt < APNS_TOKEN_LIFETIME_MS) return this.jwt.value;

    this.jwt = { value: providerToken(this.settings, now), madeAt: now };
    return this.jwt.value;
  }
}
