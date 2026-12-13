import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import type { ValidateFunction } from 'ajv';
import { buildSenders, loadConfig } from '../src/config.ts';
import { deliver } from '../src/deliver.ts';
import { silentLogger } from '../src/log.ts';
import { FcmSender } from '../src/senders/fcm.ts';
import { LogSender } from '../src/senders/log.ts';
import { providersOf, StatusBoard } from '../src/status.ts';
import { fakeFetch, json, notification, serviceAccount } from './helpers.ts';

/*
 * The owner's staging report: admin showed no pushes arriving, while the
 * service, without FCM_CREDENTIALS, reported every one "delivered". These
 * tests hold the service to saying plainly what it did not send, and why.
 */

const require = createRequire(import.meta.url);
const Ajv2020 = require('ajv/dist/2020').default as new (o: object) => { addSchema(s: object): unknown; getSchema(id: string): ValidateFunction | undefined };
const addFormats = require('ajv-formats').default as (a: unknown) => void;
const dir = fileURLToPath(new URL('../../../docs/events/', import.meta.url));
const load = (f: string) => JSON.parse(readFileSync(dir + f, 'utf8')) as object;

const base = { KAFKA_BROKERS: 'localhost:9092' };

test('a provider without keys reports every push failed, "not_configured", never delivered', async () => {
  const senders = buildSenders(loadConfig(base), silentLogger);
  assert.ok(senders.fcm instanceof LogSender);

  const results = await deliver(notification(), { senders, log: silentLogger, retryDelaysMs: [] });

  assert.deepEqual(results.map((r) => r.status), ['failed', 'failed']);
  assert.match(results[0]!.error ?? '', /^not_configured: FCM_CREDENTIALS is not set/);
  assert.match(results[1]!.error ?? '', /^not_configured: HMS_APP_ID/);
  // Not retried: waiting will not add the keys.
  assert.deepEqual(results.map((r) => r.attempts), [1, 1]);
});

test('Apple key missing in Firebase (THIRD_PARTY_AUTH_ERROR) is a plain failure with a reason, not a retried sign-in', async () => {
  const signedIn = () => json(200, { access_token: 'g-token', expires_in: 3600 });
  const refused = () => json(401, { error: { status: 'UNAUTHENTICATED', details: [{ '@type': 'type.googleapis.com/google.firebase.fcm.v1.FcmError', errorCode: 'THIRD_PARTY_AUTH_ERROR' }] } });
  const { fetch, calls } = fakeFetch([signedIn, refused, refused]);
  const sender = new FcmSender(serviceAccount(), fetch);
  const message = { delivery: notification().deliveries[0]!, data: {} };

  const outcome = await sender.send(message);
  assert.equal(outcome.status, 'failed');
  assert.match('error' in outcome ? outcome.error : '', /^apns_auth_error: .*THIRD_PARTY_AUTH_ERROR/);

  // The Google access token was fine and is kept: the next send does not sign in again.
  await sender.send(message);
  assert.equal(calls.filter((c) => c.url.includes('oauth2')).length, 1);
});

test('the status names the providers that really send, the Firebase project, and no secret', () => {
  const account = serviceAccount();
  const config = loadConfig(base);
  const fcm = new FcmSender(account, fetch);
  const built = { ...buildSenders(config, silentLogger), fcm };

  const providers = providersOf(config, built);
  assert.deepEqual(providers, {
    fcm: { configured: true, project_id: 'tastylife-test' },
    hms: { configured: false },
    apns: { configured: false, environment: 'production' },
    apns_voip: { configured: false },
  });

  const board = new StatusBoard(providers, () => Date.parse('2026-12-13T09:00:00Z'), 'push-1');
  const text = JSON.stringify(board.snapshot(true));
  assert.ok(!text.includes(account.private_key.slice(40, 80)), 'no private key');
  assert.ok(!text.includes(account.client_email), 'no service account address');
});

test('the status counts results, keeps the last failure, and follows its schema', async () => {
  const ajv = new Ajv2020({ strict: true, allErrors: true });
  addFormats(ajv);
  ajv.addSchema(load('push.status.v1.schema.json'));
  const valid = ajv.getSchema('https://schemas.tastylife.cd/events/push.status.v1.schema.json')!;

  const now = () => Date.parse('2026-12-13T09:00:00Z');
  const board = new StatusBoard(providersOf(loadConfig(base), buildSenders(loadConfig(base), silentLogger)), now, 'push-1');
  const fresh = board.snapshot(false);
  assert.ok(valid(fresh), JSON.stringify(valid.errors));
  assert.equal(fresh.last_failure, null);

  const results = await deliver(notification(), { senders: buildSenders(loadConfig(base), silentLogger), log: silentLogger, retryDelaysMs: [], now });
  board.record(results);
  const after = board.snapshot(true);

  assert.ok(valid(after), JSON.stringify(valid.errors));
  assert.deepEqual(after.counts, { notifications: 1, delivered: 0, failed: 2, unregistered: 0, expired: 0 });
  assert.equal(after.reading, true);
  assert.match(after.last_failure?.error ?? '', /^not_configured:/);
  assert.ok(valid(JSON.parse(readFileSync(`${dir}examples/push.status.v1.json`, 'utf8'))), JSON.stringify(valid.errors));
});
