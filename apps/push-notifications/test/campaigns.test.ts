import assert from 'node:assert/strict';
import { test } from 'node:test';
import { loadConfig } from '../src/config.ts';
import { limitAll, rateLimited, TokenBucket } from '../src/rate-limit.ts';
import { FcmSender } from '../src/senders/fcm.ts';
import { HmsSender } from '../src/senders/hms.ts';
import { notificationImage, type PushMessage, type Sender } from '../src/senders/types.ts';
import { fakeFetch, json, notification, serviceAccount } from './helpers.ts';

/*
 * Marketing campaigns (close-out): a picture in the notification, and a
 * limit on how fast pushes leave so a campaign to everyone is not throttled
 * by Firebase or Huawei.
 */

const campaign = (image: string) => ({ type: 'campaign', campaign_message_id: 'm-1', image });

test('only an https picture is used', () => {
  assert.equal(notificationImage(campaign('https://cdn.example.com/a.jpg')), 'https://cdn.example.com/a.jpg');
  assert.equal(notificationImage(campaign('http://cdn.example.com/a.jpg')), null);
  assert.equal(notificationImage(campaign('javascript:alert(1)')), null);
  assert.equal(notificationImage({ type: 'order.changed' }), null);
});

test('FCM shows a campaign picture on Android and iPhone', async () => {
  const { fetch, calls } = fakeFetch([() => json(200, { access_token: 'g', expires_in: 3600 }), () => json(200, { name: 'x' })]);
  await new FcmSender(serviceAccount(), fetch).send({ delivery: notification().deliveries[0]!, data: campaign('https://cdn.example.com/a.jpg') });

  const body = JSON.parse(String(calls[1]!.init.body));
  assert.equal(body.message.notification.image, 'https://cdn.example.com/a.jpg');
  assert.equal(body.message.apns.payload.aps['mutable-content'], 1);
  assert.equal(body.message.apns.fcm_options.image, 'https://cdn.example.com/a.jpg');
});

test('FCM leaves a plain notification alone', async () => {
  const { fetch, calls } = fakeFetch([() => json(200, { access_token: 'g', expires_in: 3600 }), () => json(200, { name: 'x' })]);
  await new FcmSender(serviceAccount(), fetch).send({ delivery: notification().deliveries[0]!, data: { type: 'order.changed' } });

  const body = JSON.parse(String(calls[1]!.init.body));
  assert.deepEqual(body.message.notification, { title: 'On its way', body: 'Your driver left' });
  assert.equal(body.message.apns.fcm_options, undefined);
});

test('Huawei shows a campaign picture', async () => {
  const { fetch, calls } = fakeFetch([() => json(200, { access_token: 'h', expires_in: 3600 }), () => json(200, { code: '80000000', msg: 'Success' })]);
  await new HmsSender({ appId: '1', clientId: '1', clientSecret: 's' }, fetch).send({ delivery: notification().deliveries[1]!, data: campaign('https://cdn.example.com/a.jpg') });

  const body = JSON.parse(String(calls[1]!.init.body));
  assert.equal(body.message.android.notification.image, 'https://cdn.example.com/a.jpg');
});

test('the bucket lets a second of sends through, then makes the rest wait their turn', async () => {
  let clock = 0;
  const waits: number[] = [];
  const bucket = new TokenBucket(5, () => clock, async (ms) => {
    waits.push(ms);
    clock += ms;
  });

  for (let i = 0; i < 5; i++) await bucket.take();
  assert.deepEqual(waits, []);

  await bucket.take();
  assert.deepEqual(waits, [200]);

  // After a quiet second the burst is back.
  clock += 1000;
  for (let i = 0; i < 5; i++) await bucket.take();
  assert.deepEqual(waits, [200]);
});

test('calls and delivery offers never wait behind a campaign', async () => {
  const sent: string[] = [];
  const inner: Sender = { name: 'fcm', send: async (m: PushMessage) => { sent.push(m.data.type ?? ''); return { status: 'delivered', reference: null }; } };
  const blocked = new TokenBucket(1, () => 0, () => new Promise(() => {}));
  await blocked.take();
  const sender = rateLimited(inner, 1, blocked);

  const d = notification().deliveries[0]!;
  await sender.send({ delivery: d, data: { type: 'offer.created' } });
  await sender.send({ delivery: d, data: { type: 'call.incoming' } });
  assert.deepEqual(sent, ['offer.created', 'call.incoming']);
});

test('no limit when set to 0, and Apple senders are never wrapped', () => {
  const fcm: Sender = { name: 'fcm', send: async () => ({ status: 'delivered', reference: null }) };
  const apns: Sender = { name: 'apns', send: async () => ({ status: 'delivered', reference: null }) };
  assert.equal(rateLimited(fcm, 0), fcm);
  const limited = limitAll({ fcm, hms: fcm, apns }, 10);
  assert.notEqual(limited.fcm, fcm);
  assert.equal(limited.apns, apns);
});

test('PUSH_MAX_PER_SECOND sets the limit, 300 by default', () => {
  assert.equal(loadConfig({ KAFKA_BROKERS: 'k:9092' }).maxPerSecond, 300);
  assert.equal(loadConfig({ KAFKA_BROKERS: 'k:9092', PUSH_MAX_PER_SECOND: '50' }).maxPerSecond, 50);
  assert.equal(loadConfig({ KAFKA_BROKERS: 'k:9092', PUSH_MAX_PER_SECOND: '0' }).maxPerSecond, 0);
});
