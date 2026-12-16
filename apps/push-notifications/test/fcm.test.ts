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

test('review F9: a token of another Firebase project is a configuration failure, not a dead token', async () => {
  const { fetch } = fakeFetch([signedIn, () => json(403, { error: { details: [{ '@type': 'type.googleapis.com/google.firebase.fcm.v1.FcmError', errorCode: 'SENDER_ID_MISMATCH' }] } })]);
  const outcome = await new FcmSender(serviceAccount(), fetch).send(message());
  assert.equal(outcome.status, 'failed');
  assert.match('error' in outcome ? outcome.error : '', /sender_id_mismatch/);
});

test('PR #50 review 2: a bare 404 (wrong or deleted project) is a failure, not a dead token', async () => {
  const { fetch } = fakeFetch([signedIn, () => json(404, { error: { status: 'NOT_FOUND', message: 'Requested entity was not found.' } })]);
  assert.equal((await new FcmSender(serviceAccount(), fetch).send(message())).status, 'failed');
});

test('a dead token is reported unregistered', async () => {
  for (const answer of [
    () => json(404, { error: { status: 'NOT_FOUND', details: [{ '@type': 'type.googleapis.com/google.firebase.fcm.v1.FcmError', errorCode: 'UNREGISTERED' }] } }),
    () => json(400, { error: { details: [{ '@type': 'type.googleapis.com/google.firebase.fcm.v1.FcmError', errorCode: 'UNREGISTERED' }] } }),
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

test('a delivery offer reaches Android as data the Driver app rings for, and iPhones as a time-sensitive alert (RM-47)', async () => {
  const now = Date.parse('2026-12-05T10:00:00Z');
  const { fetch, calls } = fakeFetch([signedIn, () => json(200, { name: 'projects/x/messages/2' })]);
  const delivery = {
    device_id: 3,
    service: 'fcm' as const,
    platform: 'android',
    token: 'tok-driver',
    title: 'New delivery offer',
    body: 'A delivery from Burger Lab is waiting for you.',
  };

  const outcome = await new FcmSender(serviceAccount(), fetch, () => now).send({
    delivery,
    data: { type: 'offer.created', delivery_id: 'd-1' },
    expiresAt: '2026-12-05T10:00:45Z',
  });

  assert.equal(outcome.status, 'delivered');
  const sent = JSON.parse(String(calls[1]!.init.body)).message;

  // No notification block: Firebase would display it itself, on a quiet
  // default channel, and the app could neither ring nor open full screen.
  assert.equal(sent.notification, undefined);
  assert.equal(sent.android.notification, undefined);
  assert.equal(sent.android.priority, 'high');
  assert.equal(sent.android.ttl, '45s');
  assert.deepEqual(sent.data, {
    type: 'offer.created',
    delivery_id: 'd-1',
    title: 'New delivery offer',
    body: 'A delivery from Burger Lab is waiting for you.',
    ttl_seconds: '45',
  });

  assert.deepEqual(sent.apns.payload.aps.alert, { title: 'New delivery offer', body: 'A delivery from Burger Lab is waiting for you.' });
  assert.equal(sent.apns.payload.aps.sound, 'default');
  assert.equal(sent.apns.payload.aps['interruption-level'], 'time-sensitive');
  assert.equal(sent.apns.headers['apns-priority'], '10');
  assert.equal(sent.apns.headers['apns-push-type'], 'alert');
  assert.equal(sent.apns.headers['apns-expiration'], String(now / 1000 + 45));
});

test('everything else is still a notification Firebase displays', async () => {
  const { fetch, calls } = fakeFetch([signedIn, () => json(200, {})]);
  await new FcmSender(serviceAccount(), fetch).send({ ...message(), data: { type: 'order.changed', order_id: 'o-1' } });

  const sent = JSON.parse(String(calls[1]!.init.body)).message;
  assert.deepEqual(sent.notification, { title: 'On its way', body: 'Your driver left' });
  assert.equal(sent.android.ttl, undefined);
  assert.equal(sent.apns.payload.aps['interruption-level'], undefined);
});

test('live updates: a silent order card update shows nothing and wakes the app quietly', async () => {
  const { fetch, calls } = fakeFetch([signedIn, () => json(200, { name: 'm' })]);
  await new FcmSender(serviceAccount(), fetch).send({
    delivery: notification().deliveries[0]!,
    data: { type: 'order.card', order_id: 'o-1', status: 'picked_up', eta_at: '2026-12-16T10:00:00Z' },
  });

  const body = JSON.parse(String(calls[1]!.init.body)).message;
  assert.equal(body.notification, undefined, 'nothing is shown');
  assert.equal(body.android.priority, 'high');
  assert.equal(body.apns.headers['apns-push-type'], 'background');
  assert.equal(body.apns.payload.aps['content-available'], 1);
  assert.equal(body.data.type, 'order.card');
});

test('live updates: an order\'s new status also wakes a closed iPhone app for its widget', async () => {
  const { fetch, calls } = fakeFetch([signedIn, () => json(200, { name: 'm' }), signedIn, () => json(200, { name: 'm' })]);
  const sender = new FcmSender(serviceAccount(), fetch);
  await sender.send({ delivery: notification().deliveries[0]!, data: { type: 'order.changed', order_id: 'o-1', status: 'preparing' } });

  const body = JSON.parse(String(calls[1]!.init.body)).message;
  assert.deepEqual(body.notification, { title: 'On its way', body: 'Your driver left' });
  assert.equal(body.apns.payload.aps['content-available'], 1);
  assert.equal(body.apns.payload.aps.sound, 'default');

  // Anything else is not woken for.
  await sender.send(message());
  const other = JSON.parse(String(calls[calls.length - 1]!.init.body)).message;
  assert.equal(other.apns.payload.aps['content-available'], undefined);
});
