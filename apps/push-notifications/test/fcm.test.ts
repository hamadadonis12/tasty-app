import assert from 'node:assert/strict';
import { createVerify } from 'node:crypto';
import { test } from 'node:test';
import { FcmSender } from '../src/senders/fcm.ts';
import { fakeFetch, json, notification, serviceAccount } from './helpers.ts';

const message = () => ({ delivery: notification().deliveries[0]!, data: { order_id: 'o-1' } });
const signedIn = () => json(200, { access_token: 'g-token', expires_in: 3600 });

test('signs in with a correctly signed service-account assertion, then sends', async () => {
  const account = serviceAccount();
  const { fetch, calls } = fakeFetch([signedIn, () => json(200, { name: 'projects/x/messages/1' })]);
  const outcome = await new FcmSender(account, fetch).send(message());

  assert.deepEqual(outcome, { status: 'delivered', reference: 'projects/x/messages/1' });

  const assertion = new URLSearchParams(String(calls[0]!.init.body)).get('assertion')!;
  const [h, p, sig] = assertion.split('.');
  const { createPublicKey } = await import('node:crypto');
  const ok = createVerify('RSA-SHA256').update(`${h}.${p}`).verify(createPublicKey(account.private_key), Buffer.from(sig!, 'base64url'));
  assert.ok(ok, 'assertion signature verifies');
  assert.equal(JSON.parse(Buffer.from(p!, 'base64url').toString()).scope, 'https://www.googleapis.com/auth/firebase.messaging');

  assert.equal(calls[1]!.url, 'https://fcm.googleapis.com/v1/projects/tastylife-test/messages:send');
  assert.equal((calls[1]!.init.headers as Record<string, string>).Authorization, 'Bearer g-token');
  const body = JSON.parse(String(calls[1]!.init.body));
  assert.equal(body.message.token, 'tok-ios');
  assert.deepEqual(body.message.notification, { title: 'On its way', body: 'Your driver left' });
  assert.deepEqual(body.message.data, { order_id: 'o-1' });
});

test('the access token is reused until it nears expiry', async () => {
  const { fetch, calls } = fakeFetch([signedIn, () => json(200, {}), () => json(200, {})]);
  const sender = new FcmSender(serviceAccount(), fetch);
  await sender.send(message());
  await sender.send(message());
  assert.equal(calls.filter((c) => c.url.includes('oauth2')).length, 1);
});

test('a dead or foreign token is reported unregistered', async () => {
  for (const answer of [
    () => json(404, { error: { status: 'NOT_FOUND' } }),
    () => json(400, { error: { details: [{ '@type': 'type.googleapis.com/google.firebase.fcm.v1.FcmError', errorCode: 'UNREGISTERED' }] } }),
    () => json(403, { error: { details: [{ '@type': 'type.googleapis.com/google.firebase.fcm.v1.FcmError', errorCode: 'SENDER_ID_MISMATCH' }] } }),
    () => json(400, { error: { status: 'INVALID_ARGUMENT', message: 'The registration token is not a valid FCM registration token' } }),
  ]) {
    const { fetch } = fakeFetch([signedIn, answer]);
    assert.equal((await new FcmSender(serviceAccount(), fetch).send(message())).status, 'unregistered');
  }
});

test('busy, rate-limited and network failures are retried; a refused request is not', async () => {
  const run = async (answer: () => Response) => {
    const { fetch } = fakeFetch([signedIn, answer]);
    return (await new FcmSender(serviceAccount(), fetch).send(message())).status;
  };
  assert.equal(await run(() => json(503, {})), 'retry');
  assert.equal(await run(() => json(429, {})), 'retry');
  assert.equal(await run(() => { throw new Error('socket hang up'); }), 'retry');
  assert.equal(await run(() => json(400, { error: { status: 'INVALID_ARGUMENT', message: 'Invalid JSON payload' } })), 'failed');
});

test('a refused sign-in is retried, and a 401 forces a fresh sign-in', async () => {
  const refused = fakeFetch([() => json(400, { error: 'invalid_grant' })]);
  assert.equal((await new FcmSender(serviceAccount(), refused.fetch).send(message())).status, 'retry');

  const { fetch, calls } = fakeFetch([signedIn, () => json(401, {}), signedIn, () => json(200, {})]);
  const sender = new FcmSender(serviceAccount(), fetch);
  assert.equal((await sender.send(message())).status, 'retry');
  assert.equal((await sender.send(message())).status, 'delivered');
  assert.equal(calls.filter((c) => c.url.includes('oauth2')).length, 2);
});
