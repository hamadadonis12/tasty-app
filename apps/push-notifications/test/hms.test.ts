import assert from 'node:assert/strict';
import { test } from 'node:test';
import { HmsSender } from '../src/senders/hms.ts';
import { fakeFetch, json, notification } from './helpers.ts';

const creds = { appId: '1234567', clientId: '1234567', clientSecret: 'secret' };
const message = () => ({ delivery: notification().deliveries[1]!, data: { order_id: 'o-1' } });
const signedIn = () => json(200, { access_token: 'h-token', expires_in: 3600 });

test('signs in with the OAuth client and sends to the Huawei token', async () => {
  const { fetch, calls } = fakeFetch([signedIn, () => json(200, { code: '80000000', msg: 'Success', requestId: 'r-1' })]);
  const outcome = await new HmsSender(creds, fetch).send(message());

  assert.deepEqual(outcome, { status: 'delivered', reference: 'r-1' });
  assert.equal(calls[0]!.url, 'https://oauth-login.cloud.huawei.com/oauth2/v3/token');
  const form = new URLSearchParams(String(calls[0]!.init.body));
  assert.equal(form.get('grant_type'), 'client_credentials');
  assert.equal(form.get('client_secret'), 'secret');

  assert.equal(calls[1]!.url, 'https://push-api.cloud.huawei.com/v1/1234567/messages:send');
  const body = JSON.parse(String(calls[1]!.init.body));
  assert.deepEqual(body.message.token, ['tok-hw']);
  assert.equal(body.message.android.notification.title, 'On its way');
  assert.deepEqual(JSON.parse(body.message.data), { order_id: 'o-1' });
});

test("Huawei's result codes map to delivered, unregistered, retry and failed", async () => {
  const run = async (status: number, body: unknown) => {
    const { fetch } = fakeFetch([signedIn, () => json(status, body)]);
    return (await new HmsSender(creds, fetch).send(message())).status;
  };
  assert.equal(await run(200, { code: '80300007', msg: 'All the tokens are invalid' }), 'unregistered');
  assert.equal(await run(200, { code: '80100000', msg: 'Some tokens are invalid' }), 'unregistered');
  assert.equal(await run(200, { code: '80200003', msg: 'OAuth token expired' }), 'retry');
  assert.equal(await run(200, { code: '81000001', msg: 'System inner error' }), 'retry');
  assert.equal(await run(503, {}), 'retry');
  assert.equal(await run(200, { code: '80300008', msg: 'Message body too large' }), 'failed');
});

test('an expired sign-in is dropped and renewed on the next send', async () => {
  const { fetch, calls } = fakeFetch([
    signedIn,
    () => json(200, { code: '80200003' }),
    signedIn,
    () => json(200, { code: '80000000' }),
  ]);
  const sender = new HmsSender(creds, fetch);
  assert.equal((await sender.send(message())).status, 'retry');
  assert.equal((await sender.send(message())).status, 'delivered');
  assert.equal(calls.filter((c) => c.url.includes('oauth')).length, 2);
});

test('a delivery offer goes on the Driver app offers channel and expires with the offer (RM-47)', async () => {
  const now = Date.parse('2026-12-05T10:00:00Z');
  const { fetch, calls } = fakeFetch([signedIn, () => json(200, { code: '80000000' })]);

  await new HmsSender(creds, fetch, () => now).send({
    delivery: notification().deliveries[1]!,
    data: { type: 'offer.created', delivery_id: 'd-1' },
    expiresAt: '2026-12-05T10:00:45Z',
  });

  const android = JSON.parse(String(calls[1]!.init.body)).message.android;
  assert.equal(android.ttl, '45s');
  assert.equal(android.notification.channel_id, 'delivery_offers');
  assert.equal(android.notification.default_sound, true);
  assert.equal(android.notification.use_default_vibrate, true);
});

test('other notifications keep the default channel', async () => {
  const { fetch, calls } = fakeFetch([signedIn, () => json(200, { code: '80000000' })]);
  await new HmsSender(creds, fetch).send(message());

  const android = JSON.parse(String(calls[1]!.init.body)).message.android;
  assert.equal(android.notification.channel_id, undefined);
  assert.equal(android.ttl, undefined);
});
