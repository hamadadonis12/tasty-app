import { connect, type ClientHttp2Session } from 'node:http2';
import { sign } from 'node:crypto';
import { secondsLeft, type PushMessage, type SendOutcome, type Sender } from './types.ts';

/**
 * Apple Push Notification service, directly, for iPhone Live Activities: the
 * order card on the lock screen and in the Dynamic Island (push type
 * "liveactivity"). Firebase cannot send these, so this service talks to
 * Apple itself, signed in with a token key (.p8) from the Apple Developer
 * account.
 *
 * The API writes a notification whose data has type "live_activity" and one
 * delivery per card (service "apns", the card's push token). The payload is
 * Apple's: aps.event ("update" or "end"), aps.timestamp, aps.content-state
 * (the Swift ContentState, as the API built it) and, when the order has
 * ended, aps.dismissal-date.
 */
export interface ApnsSettings {
  /** The .p8 key's contents (PEM). */
  privateKey: string;
  keyId: string;
  teamId: string;
  /** The app's bundle id; the topic is "<bundle>.push-type.liveactivity". */
  bundleId: string;
  /** api.push.apple.com, or the sandbox for development builds. */
  production: boolean;
}

export interface Http2Request {
  authority: string;
  path: string;
  headers: Record<string, string>;
  body: string;
  timeoutMs: number;
}

export interface Http2Response {
  status: number;
  headers: Record<string, string>;
  body: string;
}

/** One HTTP/2 POST. Apple accepts nothing older; tests pass their own. */
export type Http2Post = (request: Http2Request) => Promise<Http2Response>;

export const isLiveActivity = (data: Record<string, string>): boolean => data.type === 'live_activity';

/** Apple asks for a new sign-in token at most every 20 minutes and accepts one for an hour. */
const TOKEN_LIFETIME_MS = 50 * 60 * 1000;

export class ApnsSender implements Sender {
  readonly name = 'apns';
  private jwt: { value: string; madeAt: number } | null = null;

  private readonly settings: ApnsSettings;
  private readonly post: Http2Post;
  private readonly now: () => number;

  constructor(settings: ApnsSettings, post: Http2Post = http2Post(), now: () => number = Date.now) {
    this.settings = settings;
    this.post = post;
    this.now = now;
  }

  async send(push: PushMessage): Promise<SendOutcome> {
    if (!isLiveActivity(push.data)) {
      return { status: 'failed', error: 'apns carries Live Activity updates only; other notifications go through Firebase.' };
    }

    let payload: Record<string, unknown>;
    try {
      payload = this.payload(push.data);
    } catch (e) {
      return { status: 'failed', error: `Bad Live Activity data: ${(e as Error).message}` };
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
      'apns-push-type': 'liveactivity',
      'apns-topic': `${this.settings.bundleId}.push-type.liveactivity`,
      // A change the customer is waiting for: shown at once.
      'apns-priority': '10',
      'content-type': 'application/json',
      ...(ttl === null ? {} : { 'apns-expiration': String(Math.floor(this.now() / 1000) + ttl) }),
    };

    let res: Http2Response;
    try {
      res = await this.post({
        authority: this.settings.production ? 'https://api.push.apple.com' : 'https://api.sandbox.push.apple.com',
        path: `/3/device/${encodeURIComponent(push.delivery.token)}`,
        headers,
        body: JSON.stringify(payload),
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

    // The card is gone: ended on the phone, or the app removed.
    if (res.status === 410 || reason === 'BadDeviceToken' || reason === 'Unregistered') {
      return { status: 'unregistered', error };
    }
    // The sign-in token is too old: make a new one and try again.
    if (reason === 'ExpiredProviderToken') {
      this.jwt = null;
      return { status: 'retry', error };
    }
    if (res.status === 429 || res.status >= 500) return { status: 'retry', error };

    // Everything else is ours to fix (wrong key, team, topic or payload):
    // never a reason to forget a card.
    return { status: 'failed', error };
  }

  /** Apple's payload for one Live Activity update or end. */
  private payload(data: Record<string, string>): Record<string, unknown> {
    const event = data.event === 'end' ? 'end' : 'update';
    const state: unknown = JSON.parse(data.content_state ?? '');
    if (typeof state !== 'object' || state === null || Array.isArray(state)) throw new Error('content_state is not an object');

    const timestamp = Number(data.timestamp ?? Math.floor(this.now() / 1000));
    const aps: Record<string, unknown> = {
      timestamp: Number.isFinite(timestamp) ? Math.floor(timestamp) : Math.floor(this.now() / 1000),
      event,
      'content-state': state,
    };

    const dismissal = Number(data.dismissal_date);
    if (event === 'end' && Number.isFinite(dismissal) && dismissal > 0) aps['dismissal-date'] = Math.floor(dismissal);

    return { aps };
  }

  /** The provider token: an ES256 JWT made with the .p8 key, reused for 50 minutes. */
  private token(): string {
    const now = this.now();
    if (this.jwt && now - this.jwt.madeAt < TOKEN_LIFETIME_MS) return this.jwt.value;

    this.jwt = { value: providerToken(this.settings, now), madeAt: now };
    return this.jwt.value;
  }
}

/** Apple's provider token: an ES256 JWT signed with the .p8 key. Also used for call pushes (apns_voip.ts). */
export function providerToken(key: { privateKey: string; keyId: string; teamId: string }, now: number): string {
  const encode = (o: object) => Buffer.from(JSON.stringify(o)).toString('base64url');
  const unsigned = `${encode({ alg: 'ES256', kid: key.keyId })}.${encode({ iss: key.teamId, iat: Math.floor(now / 1000) })}`;
  const signature = sign('sha256', Buffer.from(unsigned), { key: key.privateKey, dsaEncoding: 'ieee-p1363' }).toString('base64url');

  return `${unsigned}.${signature}`;
}

/** Apple asks for a new sign-in token at most every 20 minutes and accepts one for an hour. */
export const APNS_TOKEN_LIFETIME_MS = TOKEN_LIFETIME_MS;

/**
 * The real HTTP/2 client: one connection per Apple host, kept open and
 * reopened when it closes, as Apple asks.
 */
export function http2Post(): Http2Post {
  const sessions = new Map<string, ClientHttp2Session>();

  const session = (authority: string): ClientHttp2Session => {
    const open = sessions.get(authority);
    if (open && !open.closed && !open.destroyed) return open;

    const created = connect(authority);
    created.on('error', () => sessions.delete(authority));
    created.on('close', () => sessions.delete(authority));
    created.on('goaway', () => sessions.delete(authority));
    created.unref();
    sessions.set(authority, created);
    return created;
  };

  return ({ authority, path, headers, body, timeoutMs }) =>
    new Promise<Http2Response>((resolve, reject) => {
      const stream = session(authority).request({ ':method': 'POST', ':path': path, ...headers });
      let status = 0;
      const answer: Record<string, string> = {};
      let text = '';

      stream.setTimeout(timeoutMs, () => stream.close());
      stream.on('response', (h) => {
        status = Number(h[':status'] ?? 0);
        for (const [k, v] of Object.entries(h)) if (!k.startsWith(':') && v !== undefined) answer[k] = String(v);
      });
      stream.setEncoding('utf8');
      stream.on('data', (chunk: string) => (text += chunk));
      stream.on('end', () => (status === 0 ? reject(new Error('No answer from Apple.')) : resolve({ status, headers: answer, body: text })));
      stream.on('error', reject);
      stream.on('close', () => status === 0 && reject(new Error('The connection to Apple closed without an answer.')));
      stream.end(body);
    });
}
