import assert from 'node:assert/strict';
import { generateKeyPairSync, verify } from 'node:crypto';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { buildSenders, loadConfig } from '../src/config.ts';
import { deliver } from '../src/deliver.ts';
import { silentLogger } from '../src/log.ts';
import { ApnsSender, type Http2Request, type Http2Response } from '../src/senders/apns.ts';
import { LogSender } from '../src/senders/log.ts';
import { notification } from './helpers.ts';

/*
 * iPhone Live Activities, straight to Apple (push type "liveactivity"): the
 * order card on the lock screen and in the Dynamic Island while the app is
 * closed.
 */

const key = () => {
  const { privateKey, publicKey } = generateKeyPairSync('ec', { namedCurve: 'prime256v1' });
  return { pem: privateKey.export({ type: 'pkcs8', format: 'pem' }).toString(), publicKey };
};

const NOW = Date.parse('2026-12-10T12:00:00Z');

const state = { headline: 'Your order is on its way', status: 'picked_up', progress: 0.8, etaEpoch: 1797000000, driverName: 'Papy' };

const liveData = (over: Record<string, string> = {}) => ({
  type: 'live_activity',
  event: 'update',
  order_id: 'o-1',
  timestamp: '1796990000',
  content_state: JSON.stringify(state),
  ...over,
});

const delivery = { device_id: 7, service: 'apns' as const, platform: 'ios', token: 'abc123', title: '', body: '' };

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

const ok = (): Http2Response => ({ status: 200, headers: { 'apns-id': 'id-1' }, body: '' });
const no = (status: number, reason: string) => (): Http2Response => ({ status, headers: {}, body: JSON.stringify({ reason }) });

const sender = (post: (r: Http2Request) => Promise<Http2Response>, pem = key().pem, now = () => NOW) =>
  new ApnsSender({ privateKey: pem, keyId: 'KEY123', teamId: 'TEAM45', bundleId: 'com.hagobsarkissian.tastylife', production: true }, post, now);

test('sends a Live Activity update the way Apple expects it', async () => {
  const k = key();
  const { post, calls } = apple([ok]);
  const outcome = await sender(post, k.pem).send({ delivery, data: liveData(), expiresAt: '2026-12-10T13:00:00Z' });

  assert.deepEqual(outcome, { status: 'delivered', reference: 'id-1' });
  const call = calls[0]!;
  assert.equal(call.authority, 'https://api.push.apple.com');
  assert.equal(call.path, '/3/device/abc123');
  assert.equal(call.headers['apns-push-type'], 'liveactivity');
  assert.equal(call.headers['apns-topic'], 'com.hagobsarkissian.tastylife.push-type.liveactivity');
  assert.equal(call.headers['apns-priority'], '10');
  assert.equal(call.headers['apns-expiration'], String(Math.floor(NOW / 1000) + 3600));

  const body = JSON.parse(call.body);
  assert.deepEqual(body, { aps: { timestamp: 1796990000, event: 'update', 'content-state': state } });

  // Signed in with an ES256 token made from the .p8 key.
  const jwt = call.headers.authorization!.replace(/^bearer /, '');
  const [h, p, sig] = jwt.split('.');
  assert.deepEqual(JSON.parse(Buffer.from(h!, 'base64url').toString()), { alg: 'ES256', kid: 'KEY123' });
  assert.deepEqual(JSON.parse(Buffer.from(p!, 'base64url').toString()), { iss: 'TEAM45', iat: Math.floor(NOW / 1000) });
  assert.ok(verify('sha256', Buffer.from(`${h}.${p}`), { key: k.publicKey, dsaEncoding: 'ieee-p1363' }, Buffer.from(sig!, 'base64url')));
});

test('the end of an order closes the card at the time the API chose', async () => {
  const { post, calls } = apple([ok]);
  await sender(post).send({ delivery, data: liveData({ event: 'end', dismissal_date: '1796991000' }) });

  const aps = JSON.parse(calls[0]!.body).aps;
  assert.equal(aps.event, 'end');
  assert.equal(aps['dismissal-date'], 1796991000);
});

test('the sign-in token is reused, and made again when Apple says it is too old', async () => {
  let now = NOW;
  const { post, calls } = apple([ok, ok, no(403, 'ExpiredProviderToken'), ok]);
  const s = sender(post, key().pem, () => now);

  await s.send({ delivery, data: liveData() });
  await s.send({ delivery, data: liveData() });
  assert.equal(calls[0]!.headers.authorization, calls[1]!.headers.authorization);

  now += 1000;
  assert.equal((await s.send({ delivery, data: liveData() })).status, 'retry');
  await s.send({ delivery, data: liveData() });
  assert.notEqual(calls[3]!.headers.authorization, calls[0]!.headers.authorization);
});

test('a card Apple no longer knows is reported unregistered; passing trouble is retried', async () => {
  assert.equal((await sender(apple([no(410, 'Unregistered')]).post).send({ delivery, data: liveData() })).status, 'unregistered');
  assert.equal((await sender(apple([no(400, 'BadDeviceToken')]).post).send({ delivery, data: liveData() })).status, 'unregistered');
  assert.equal((await sender(apple([no(429, 'TooManyRequests')]).post).send({ delivery, data: liveData() })).status, 'retry');
  assert.equal((await sender(apple([no(503, 'ServiceUnavailable')]).post).send({ delivery, data: liveData() })).status, 'retry');
  // A wrong topic is a setup mistake, not a dead card.
  assert.equal((await sender(apple([no(400, 'DeviceTokenNotForTopic')]).post).send({ delivery, data: liveData() })).status, 'failed');
  // No answer at all is worth another try.
  const broken = async () => {
    throw new Error('socket hang up');
  };
  assert.equal((await sender(broken).send({ delivery, data: liveData() })).status, 'retry');
});

test('only Live Activity updates go this way, and only with a proper content state', async () => {
  const { post, calls } = apple([]);
  assert.equal((await sender(post).send({ delivery, data: { type: 'order.changed' } })).status, 'failed');
  assert.equal((await sender(post).send({ delivery, data: liveData({ content_state: '[1]' }) })).status, 'failed');
  assert.equal(calls.length, 0);
});

test('without a key, updates are logged, not sent; with one, the real sender is used', () => {
  const base = { KAFKA_BROKERS: 'localhost:9092' };
  assert.ok(buildSenders(loadConfig(base), silentLogger).apns instanceof LogSender);

  const dir = mkdtempSync(join(tmpdir(), 'apns-'));
  const path = join(dir, 'AuthKey.p8');
  writeFileSync(path, key().pem);
  const config = loadConfig({ ...base, APNS_KEY_PATH: path, APNS_KEY_ID: 'K', APNS_TEAM_ID: 'T', APNS_ENVIRONMENT: 'sandbox' });
  assert.equal(config.apns.production, false);
  assert.equal(config.apns.bundleId, 'com.hagobsarkissian.tastylife');
  assert.ok(buildSenders(config, silentLogger).apns instanceof ApnsSender);
});

test('the Live Activity topic follows the Customer app\'s iPhone bundle id', () => {
  const base = { KAFKA_BROKERS: 'localhost:9092' };
  // The iPhone app is com.hagobsarkissian.tastylife; Android's id
  // (com.tastylife.customer) must not be the default here.
  assert.equal(loadConfig(base).apns.bundleId, 'com.hagobsarkissian.tastylife');
  assert.equal(loadConfig({ ...base, APNS_CUSTOMER_BUNDLE_ID: ' com.example.app ' }).apns.bundleId, 'com.example.app');
  // The old name still works, the new one wins.
  assert.equal(loadConfig({ ...base, APNS_BUNDLE_ID: 'com.old.app' }).apns.bundleId, 'com.old.app');
  assert.equal(loadConfig({ ...base, APNS_BUNDLE_ID: 'com.old.app', APNS_CUSTOMER_BUNDLE_ID: 'com.new.app' }).apns.bundleId, 'com.new.app');
  // Calls ring on the same app unless told otherwise.
  assert.equal(loadConfig({ ...base, APNS_CUSTOMER_BUNDLE_ID: 'com.new.app' }).apnsVoip.customerBundleId, 'com.new.app');
});

test('an apns delivery with no apns sender ends as a failure with a reason', async () => {
  const n = notification({ data: liveData(), deliveries: [delivery] });
  const never = { name: 'x', send: async () => ({ status: 'delivered' as const, reference: null }) };
  const results = await deliver(n, { senders: { fcm: never, hms: never }, log: silentLogger, retryDelaysMs: [] });
  assert.equal(results[0]!.status, 'failed');
  assert.match(results[0]!.error ?? '', /No sender for apns/);
});
