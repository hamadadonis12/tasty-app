import { generateKeyPairSync } from 'node:crypto';
import type { Notification } from '../src/contract.ts';

export const notification = (over: Partial<Notification> = {}): Notification => ({
  schema: 1,
  id: 'n-1',
  app: 'customer',
  created_at: '2026-12-02T10:00:00Z',
  expires_at: '2099-01-01T00:00:00Z',
  data: { order_id: 'o-1' },
  deliveries: [
    { device_id: 1, service: 'fcm', platform: 'ios', token: 'tok-ios', title: 'On its way', body: 'Your driver left' },
    { device_id: 2, service: 'hms', platform: 'huawei', token: 'tok-hw', title: 'On its way', body: 'Your driver left' },
  ],
  ...over,
});

export interface Call {
  url: string;
  init: RequestInit;
}

/** A fetch that answers from a list and records every call. */
export function fakeFetch(answers: Array<(call: Call) => Response>): { fetch: typeof fetch; calls: Call[] } {
  const calls: Call[] = [];
  const impl = (async (url: string | URL | Request, init: RequestInit = {}) => {
    const call = { url: String(url), init };
    calls.push(call);
    const answer = answers.shift();
    if (!answer) throw new Error(`Unexpected request to ${call.url}`);
    return answer(call);
  }) as typeof fetch;
  return { fetch: impl, calls };
}

export const json = (status: number, body: unknown) =>
  new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });

export const serviceAccount = () => {
  const { privateKey } = generateKeyPairSync('rsa', { modulusLength: 2048 });
  return {
    project_id: 'tastylife-test',
    client_email: 'push@tastylife-test.iam.gserviceaccount.com',
    private_key: privateKey.export({ type: 'pkcs8', format: 'pem' }).toString(),
    token_uri: 'https://oauth2.googleapis.com/token',
  };
};
