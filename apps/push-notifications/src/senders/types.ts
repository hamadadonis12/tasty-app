import type { Delivery } from '../contract.ts';

/**
 * What one attempt at one phone came to.
 *
 * - delivered: the provider accepted it.
 * - unregistered: the token is dead (app removed, token replaced, wrong
 *   project). Never retried; the API forgets the token.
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
  data: Record<string, string>;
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
