import assert from 'node:assert/strict';
import { generateKeyPairSync, verify } from 'node:crypto';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { buildSenders, loadConfig } from '../src/config.ts';
import { parseNotification } from '../src/contract.ts';
import { deliver } from '../src/deliver.ts';
import { silentLogger } from '../src/log.ts';
import type { Http2Request, Http2Response } from '../src/senders/apns.ts';
import { ApnsVoipSender } from '../src/senders/apns_voip.ts';
import { FcmSender } from '../src/senders/fcm.ts';
import { HmsSender } from '../src/senders/hms.ts';
import { LogSender } from '../src/senders/log.ts';
import type { Sender } from '../src/senders/types.ts';
import { fakeFetch, json, notification, serviceAccount } from './helpers.ts';

/*
 * In-app calls between a customer and their driver (docs/ops/in-app-calls.md):
 * a ringing call reaches a closed app - an iPhone through Apple PushKit
 * (service apns_voip), Android through a high-priority Firebase data
 * message - and a call that stopped ringing is a silent message.
 */

const NOW = Date.parse('2026-12-11T12:00:00Z');
const CALL = '0b7e4c4e-6a8f-4f6e-9a54-1c2d3e4f5a6b';

const ringing = (over: Record<string, string> = {}) => ({
  type: 'call.incoming',
  call_id: CALL,
  caller: 'driver',
  caller_name: 'Patrick',
  order_reference: 'TL-1042',
  ...over,
});

const key = () => {
  const { privateKey, publicKey } = generateKeyPairSync('ec', { namedCurve: 'prime256v1' });
  return { pem: privateKey.export({ type: 'pkcs8', format: 'pem' }).toString(), publicKey };
};

const voipDelivery = { device_id: 9, service: 'apns_voip' as const, platform: 'ios', token: 'a1b2c3', title: 'Appel entrant', body: 'Patrick vous appelle' };

function apple(answers: Array<() => Http2Response>) {
  const calls: Http2Request[] = [];
  const post = async (r: Http2Request) => {
    calls.push(r);
    const next = answers.shift();
    if (!next) throw new Error('Unexpected request');
    return next();
  };
  return { post, calls };
}

const ok = (): Http2Response => ({ status: 200, headers: { 'apns-id': 'id-9' }, body: '' });
const no = (status: number, reason: string) => (): Http2Response => ({ status, headers: {}, body: JSON.stringify({ reason }) });

const voip = (post: (r: Http2Request) => Promise<Http2Response>, pem = key().pem) =>
  new ApnsVoipSender(
    { privateKey: pem, keyId: 'KEY123', teamId: 'TEAM45', bundleIds: { customer: 'com.hagobsarkissian.tastylife', driver: 'com.tastylife.driver' }, production: true },
    post,
    () => NOW,
  );

test('the contract accepts a PushKit delivery', () => {
  const parsed = parseNotification(JSON.stringify(notification({ app: 'customer', data: ringing(), deliveries: [voipDelivery] })));
  assert.equal(parsed.deliveries[0]!.service, 'apns_voip');
});

test('an iPhone rings through PushKit, on the right app, expiring with the ringing', async () => {
  const k = key();
  const { post, calls } = apple([ok]);
  const outcome = await voip(post, k.pem).send({ delivery: voipDelivery, app: 'customer', data: ringing(), expiresAt: '2026-12-11T12:00:45Z' });

  assert.deepEqual(outcome, { status: 'delivered', reference: 'id-9' });
  const call = calls[0]!;
  assert.equal(call.authority, 'https://api.push.apple.com');
  assert.equal(call.path, '/3/device/a1b2c3');
  assert.equal(call.headers['apns-push-type'], 'voip');
  assert.equal(call.headers['apns-topic'], 'com.hagobsarkissian.tastylife.voip');
  assert.equal(call.headers['apns-priority'], '10');
  assert.equal(call.headers['apns-expiration'], String(NOW / 1000 + 45));

  // What AppDelegate.swift reads: the call's UUID, a first name, and a
  // handle that is the order reference - never a phone number.
  assert.deepEqual(JSON.parse(call.body), {
    aps: {},
    id: CALL,
    nameCaller: 'Patrick',
    handle: 'TL-1042',
    isVideo: false,
    call_id: CALL,
    caller: 'driver',
    order_reference: 'TL-1042',
  });

  const [h, p, sig] = call.headers.authorization!.replace(/^bearer /, '').split('.');
  assert.ok(verify('sha256', Buffer.from(`${h}.${p}`), { key: k.publicKey, dsaEncoding: 'ieee-p1363' }, Buffer.from(sig!, 'base64url')));

  const driver = apple([ok]);
  await voip(driver.post).send({ delivery: voipDelivery, app: 'driver', data: ringing() });
  assert.equal(driver.calls[0]!.headers['apns-topic'], 'com.tastylife.driver.voip');
  // Without an expiry: Apple tries once and never stores it.
  assert.equal(driver.calls[0]!.headers['apns-expiration'], '0');
});

test('PushKit carries incoming calls only: Apple stops an app that gets one without a call', async () => {
  const { post, calls } = apple([]);
  assert.equal((await voip(post).send({ delivery: voipDelivery, app: 'customer', data: { type: 'call.ended', call_id: CALL } })).status, 'failed');
  assert.equal((await voip(post).send({ delivery: voipDelivery, app: 'customer', data: { type: 'order.changed' } })).status, 'failed');
  assert.equal((await voip(post).send({ delivery: voipDelivery, app: 'customer', data: ringing({ call_id: 'not-a-uuid' }) })).status, 'failed');
  assert.equal((await voip(post).send({ delivery: voipDelivery, data: ringing() })).status, 'failed');
  assert.equal(calls.length, 0);
});

test("Apple's answers: a gone token is unregistered, passing trouble retried", async () => {
  const send = async (answer: () => Http2Response) => (await voip(apple([answer]).post).send({ delivery: voipDelivery, app: 'driver', data: ringing() })).status;
  assert.equal(await send(no(410, 'Unregistered')), 'unregistered');
  assert.equal(await send(no(400, 'BadDeviceToken')), 'unregistered');
  assert.equal(await send(no(429, 'TooManyRequests')), 'retry');
  assert.equal(await send(no(403, 'ExpiredProviderToken')), 'retry');
  assert.equal(await send(no(400, 'DeviceTokenNotForTopic')), 'failed');
});

test('the deliverer hands the app to the PushKit sender', async () => {
  const seen: Array<string | undefined> = [];
  const spy: Sender = { name: 'apns_voip', send: async (m) => (seen.push(m.app), { status: 'delivered', reference: null }) };
  const never: Sender = { name: 'x', send: async () => ({ status: 'failed', error: 'no' }) };
  const results = await deliver(notification({ app: 'driver', data: ringing(), deliveries: [voipDelivery] }), { senders: { fcm: never, hms: never, apns_voip: spy }, log: silentLogger, retryDelaysMs: [] });
  assert.equal(results[0]!.status, 'delivered');
  assert.deepEqual(seen, ['driver']);
});

test('Android rings from a high-priority data message; an iPhone without PushKit gets a time-sensitive alert', async () => {
  const signedIn = () => json(200, { access_token: 'g-token', expires_in: 3600 });
  const { fetch, calls } = fakeFetch([signedIn, () => json(200, { name: 'projects/x/messages/2' })]);
  const delivery = { ...notification().deliveries[0]!, title: 'Incoming call', body: 'Patrick is calling you about order TL-1042.' };

  await new FcmSender(serviceAccount(), fetch, () => NOW).send({ delivery, data: ringing(), expiresAt: '2026-12-11T12:00:45Z' });
  const sent = JSON.parse(String(calls[1]!.init.body)).message;

  assert.equal(sent.notification, undefined);
  assert.equal(sent.android.priority, 'high');
  assert.equal(sent.android.ttl, '45s');
  assert.equal(sent.data.type, 'call.incoming');
  assert.equal(sent.data.title, 'Incoming call');
  assert.equal(sent.apns.payload.aps['interruption-level'], 'time-sensitive');
  assert.equal(sent.apns.headers['apns-expiration'], String(NOW / 1000 + 45));
});

test('a call that stopped ringing is silent everywhere', async () => {
  const signedIn = () => json(200, { access_token: 'g-token', expires_in: 3600 });
  const { fetch, calls } = fakeFetch([signedIn, () => json(200, { name: 'projects/x/messages/3' })]);
  await new FcmSender(serviceAccount(), fetch, () => NOW).send({ delivery: notification().deliveries[0]!, data: { type: 'call.ended', call_id: CALL, status: 'cancelled' }, expiresAt: '2026-12-11T12:02:00Z' });

  const sent = JSON.parse(String(calls[1]!.init.body)).message;
  assert.equal(sent.notification, undefined);
  assert.deepEqual(sent.data, { type: 'call.ended', call_id: CALL, status: 'cancelled' });
  assert.equal(sent.apns.headers['apns-push-type'], 'background');
  assert.deepEqual(sent.apns.payload.aps, { 'content-available': 1 });

  const hms = fakeFetch([() => json(200, { access_token: 'h', expires_in: 3600 }), () => json(200, { code: '80000000', requestId: 'r' })]);
  await new HmsSender({ appId: '1', clientId: '1', clientSecret: 's' }, hms.fetch, () => NOW).send({ delivery: notification().deliveries[1]!, data: { type: 'call.ended', call_id: CALL }, expiresAt: '2026-12-11T12:02:00Z' });
  const message = JSON.parse(String(hms.calls[1]!.init.body)).message;
  assert.equal(message.notification, undefined);
  assert.equal(message.android.notification, undefined);
  assert.equal(message.android.ttl, '120s');
});

test('PushKit is off until enabled with a key; then the real sender is used', () => {
  const base = { KAFKA_BROKERS: 'localhost:9092' };
  assert.ok(buildSenders(loadConfig(base), silentLogger).apns_voip instanceof LogSender);

  const dir = mkdtempSync(join(tmpdir(), 'voip-'));
  const path = join(dir, 'AuthKey.p8');
  writeFileSync(path, key().pem);
  const withKey = { ...base, APNS_KEY_PATH: path, APNS_KEY_ID: 'K', APNS_TEAM_ID: 'T' };
  assert.ok(buildSenders(loadConfig(withKey), silentLogger).apns_voip instanceof LogSender, 'a key alone must not switch PushKit on');

  const config = loadConfig({ ...withKey, APNS_VOIP_ENABLED: 'true', APNS_VOIP_DRIVER_BUNDLE_ID: 'cd.tastylife.driver' });
  assert.equal(config.apnsVoip.driverBundleId, 'cd.tastylife.driver');
  assert.equal(config.apnsVoip.customerBundleId, 'com.hagobsarkissian.tastylife');
  assert.ok(buildSenders(config, silentLogger).apns_voip instanceof ApnsVoipSender);
});
