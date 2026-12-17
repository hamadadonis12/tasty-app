import type { Delivery } from '../contract.ts';

/**
 * What one attempt at one phone came to.
 *
 * - delivered: the provider accepted it.
 * - unregistered: the token is dead (app removed, token replaced). Never
 *   retried; the API forgets the token. A token of another Firebase project
 *   is "failed" instead: that is a misconfiguration (review F9).
 * - retry: a passing problem (provider busy, network, expired sign-in).
 * - failed: refused for good (malformed request). Not retried.
 */
export type SendOutcome =
  | { status: 'delivered'; reference: string | null }
  | { status: 'unregistered'; error: string }
  | { status: 'retry'; error: string }
  | { status: 'failed'; error: string };

export interface PushMessage {
  delivery: Delivery;
  /** The app the notification is for; a call push goes to that app's bundle. */
  app?: 'customer' | 'driver';
  data: Record<string, string>;
  /** The notification's expires_at: a provider holding it for a phone that is off drops it then. */
  expiresAt?: string;
}

/**
 * A new delivery offer (RM-47). The driver has seconds to answer and the
 * phone is usually in a pocket or a holder, so it is sent differently from
 * everything else: see each sender.
 */
export const isDeliveryOffer = (data: Record<string, string>): boolean => data.type === 'offer.created';

/**
 * An in-app call between a customer and their driver (docs/ops/in-app-calls.md).
 * "call.incoming" rings: it must arrive now or never, so it is sent at the
 * highest priority and expires with the ringing. "call.ended" is silent and
 * only takes a ringing screen down.
 */
export const isIncomingCall = (data: Record<string, string>): boolean => data.type === 'call.incoming';
export const isCallEnded = (data: Record<string, string>): boolean => data.type === 'call.ended';

/**
 * The order card kept up to date while the app is closed
 * (docs/ops/live-updates.md). "order.card" is silent: the arrival window,
 * "running late" or the driver changed without a new status, and only the
 * Android order card and the home screen widgets are redrawn. "order.changed"
 * is the usual alert; on an iPhone it also wakes the app for a moment so the
 * home screen widget follows.
 */
export const isOrderCard = (data: Record<string, string>): boolean => data.type === 'order.card';
export const isOrderChanged = (data: Record<string, string>): boolean => data.type === 'order.changed';

/** The Driver app's notification channel for offers (OfferAlerts.kt). */
export const OFFER_CHANNEL = 'delivery_offers';

/**
 * A marketing campaign's picture (data.image), shown in the notification.
 * Only an HTTPS address is used: the phone fetches it itself, and a plain
 * HTTP or odd address is dropped rather than sent on.
 */
export function notificationImage(data: Record<string, string>): string | null {
  const image = data.image;
  if (typeof image !== 'string' || image.length > 500) return null;
  try {
    return new URL(image).protocol === 'https:' ? image : null;
  } catch {
    return null;
  }
}

/** Whole seconds until expiresAt, at least 1; null without an expiry. */
export function secondsLeft(expiresAt: string | undefined, now: number): number | null {
  if (!expiresAt) return null;
  const at = Date.parse(expiresAt);
  if (Number.isNaN(at)) return null;
  return Math.max(1, Math.floor((at - now) / 1000));
}

export interface Sender {
  readonly name: string;
  send(message: PushMessage): Promise<SendOutcome>;
}

export type Fetch = typeof fetch;

/** A network failure is always worth another try. */
export async function safeFetch(fetchImpl: Fetch, url: string, init: RequestInit, timeoutMs: number): Promise<Response | { networkError: string }> {
  try {
    return await fetchImpl(url, { ...init, signal: AbortSignal.timeout(timeoutMs) });
  } catch (e) {
    return { networkError: e instanceof Error ? e.message : String(e) };
  }
}
