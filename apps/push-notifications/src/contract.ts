/**
 * The messages this service reads and writes. The API publishes them, so a
 * change here is a change to the API's KafkaPushGateway and push:results too.
 *
 * Topic push.notifications (written by the API, read here):
 *   one notification for one person, already rendered per phone in the
 *   language that phone uses.
 *
 * Topic push.results (written here, read by the API):
 *   what happened on each phone. The API acts on "unregistered" by forgetting
 *   that phone's token; the rest is for monitoring.
 */

export const SCHEMA = 1;

/**
 * fcm and hms carry notifications; apns carries iPhone Live Activity updates
 * only; apns_voip makes an iPhone ring for an in-app call (Apple PushKit),
 * only ever for "call.incoming" (docs/ops/in-app-calls.md).
 */
export type PushService = 'fcm' | 'hms' | 'apns' | 'apns_voip';

export interface Delivery {
  /** The API's id for this phone. */
  device_id: number;
  service: PushService;
  platform: string;
  token: string;
  title: string;
  body: string;
}

export interface Notification {
  schema: number;
  id: string;
  app: 'customer' | 'driver';
  created_at: string;
  /** After this, the notification is stale and is not sent. */
  expires_at: string;
  data: Record<string, string>;
  deliveries: Delivery[];
}

export type ResultStatus = 'delivered' | 'unregistered' | 'failed' | 'expired';

export interface DeliveryResult {
  schema: number;
  notification_id: string;
  device_id: number;
  token: string;
  service: PushService;
  status: ResultStatus;
  reference: string | null;
  error: string | null;
  attempts: number;
  at: string;
}

export class InvalidMessage extends Error {}

const isString = (v: unknown): v is string => typeof v === 'string';

/** Reads one message from the wire, refusing anything malformed. */
export function parseNotification(raw: Buffer | string | null | undefined): Notification {
  if (raw === null || raw === undefined) throw new InvalidMessage('Empty message.');

  let value: unknown;
  try {
    value = JSON.parse(raw.toString());
  } catch {
    throw new InvalidMessage('Not JSON.');
  }

  if (typeof value !== 'object' || value === null) throw new InvalidMessage('Not an object.');
  const m = value as Record<string, unknown>;

  if (m.schema !== SCHEMA) throw new InvalidMessage(`Unsupported schema ${String(m.schema)}.`);
  if (!isString(m.id) || m.id === '') throw new InvalidMessage('Missing id.');
  if (m.app !== 'customer' && m.app !== 'driver') throw new InvalidMessage('Unknown app.');
  if (!isString(m.created_at) || Number.isNaN(Date.parse(m.created_at))) throw new InvalidMessage('Bad created_at.');
  if (!isString(m.expires_at) || Number.isNaN(Date.parse(m.expires_at))) throw new InvalidMessage('Bad expires_at.');

  const data: Record<string, string> = {};
  if (m.data !== undefined && m.data !== null) {
    if (typeof m.data !== 'object' || Array.isArray(m.data)) throw new InvalidMessage('Bad data.');
    for (const [k, v] of Object.entries(m.data as Record<string, unknown>)) {
      // Both providers carry data as strings.
      data[k] = typeof v === 'string' ? v : JSON.stringify(v);
    }
  }

  if (!Array.isArray(m.deliveries)) throw new InvalidMessage('Missing deliveries.');
  const deliveries = m.deliveries.map((d: unknown, i: number): Delivery => {
    if (typeof d !== 'object' || d === null) throw new InvalidMessage(`Delivery ${i} is not an object.`);
    const x = d as Record<string, unknown>;
    if (!Number.isInteger(x.device_id)) throw new InvalidMessage(`Delivery ${i}: bad device_id.`);
    if (x.service !== 'fcm' && x.service !== 'hms' && x.service !== 'apns' && x.service !== 'apns_voip') throw new InvalidMessage(`Delivery ${i}: unknown service.`);
    if (!isString(x.token) || x.token === '' || x.token.length > 512) throw new InvalidMessage(`Delivery ${i}: bad token.`);
    if (!isString(x.title) || !isString(x.body)) throw new InvalidMessage(`Delivery ${i}: missing text.`);

    return {
      device_id: x.device_id as number,
      service: x.service,
      platform: isString(x.platform) ? x.platform : 'unknown',
      token: x.token,
      title: x.title,
      body: x.body,
    };
  });

  return {
    schema: SCHEMA,
    id: m.id,
    app: m.app,
    created_at: m.created_at,
    expires_at: m.expires_at,
    data,
    deliveries,
  };
}
