import assert from 'node:assert/strict';
import { test } from 'node:test';
import { deliver } from '../src/deliver.ts';
import { silentLogger } from '../src/log.ts';
import type { SendOutcome, Sender } from '../src/senders/types.ts';
import { notification } from './helpers.ts';

const scripted = (name: string, outcomes: SendOutcome[]): Sender & { calls: number } => {
  const s = {
    name,
    calls: 0,
    async send() {
      s.calls++;
      return outcomes.shift() ?? { status: 'failed', error: 'script ended' };
    },
  };
  return s as Sender & { calls: number };
};

const fixedNow = () => Date.parse('2026-12-02T10:00:05Z');
const noSleep = async () => {};

test('each phone goes to its own provider and gets its own result', async () => {
  const fcm = scripted('fcm', [{ status: 'delivered', reference: 'f-1' }]);
  const hms = scripted('hms', [{ status: 'unregistered', error: '80300007' }]);

  const results = await deliver(notification(), { senders: { fcm, hms }, log: silentLogger, now: fixedNow, sleep: noSleep });

  assert.deepEqual(
    results.map((r) => [r.device_id, r.service, r.status, r.reference, r.attempts]),
    [
      [1, 'fcm', 'delivered', 'f-1', 1],
      [2, 'hms', 'unregistered', null, 1],
    ],
  );
  assert.equal(results[0]!.notification_id, 'n-1');
  assert.equal(results[0]!.token, 'tok-ios');
  assert.equal(results[0]!.at, '2026-12-02T10:00:05.000Z');
});

test('passing problems are tried three times in all, with waits between', async () => {
  const waits: number[] = [];
  const fcm = scripted('fcm', [
    { status: 'retry', error: '503' },
    { status: 'retry', error: '503' },
    { status: 'delivered', reference: null },
  ]);
  const hms = scripted('hms', [
    { status: 'retry', error: 'busy' },
    { status: 'retry', error: 'busy' },
    { status: 'retry', error: 'busy' },
  ]);

  const results = await deliver(notification(), {
    senders: { fcm, hms },
    log: silentLogger,
    now: fixedNow,
    retryDelaysMs: [10, 40],
    sleep: async (ms) => void waits.push(ms),
  });

  assert.equal(results[0]!.status, 'delivered');
  assert.equal(results[0]!.attempts, 3);
  assert.equal(results[1]!.status, 'failed');
  assert.equal(results[1]!.attempts, 3);
  assert.equal(results[1]!.error, 'busy');
  assert.equal(hms.calls, 3);
  assert.deepEqual(waits.sort(), [10, 10, 40, 40]);
});

test('a dead token or a refused request is not retried', async () => {
  const fcm = scripted('fcm', [{ status: 'failed', error: 'bad payload' }]);
  const hms = scripted('hms', [{ status: 'unregistered', error: 'gone' }]);
  await deliver(notification(), { senders: { fcm, hms }, log: silentLogger, now: fixedNow, sleep: noSleep });
  assert.equal(fcm.calls, 1);
  assert.equal(hms.calls, 1);
});

test('a provider that throws counts as a passing problem, not a crash', async () => {
  const fcm: Sender = { name: 'fcm', send: async () => { throw new Error('boom'); } };
  const hms = scripted('hms', [{ status: 'delivered', reference: null }]);
  const results = await deliver(notification(), { senders: { fcm, hms }, log: silentLogger, now: fixedNow, sleep: noSleep, retryDelaysMs: [] });
  assert.equal(results[0]!.status, 'failed');
  assert.equal(results[0]!.error, 'boom');
  assert.equal(results[1]!.status, 'delivered');
});

test('a notification past its expiry is not sent', async () => {
  const fcm = scripted('fcm', []);
  const hms = scripted('hms', []);
  const results = await deliver(notification({ expires_at: '2026-12-02T10:00:00Z' }), {
    senders: { fcm, hms },
    log: silentLogger,
    now: fixedNow,
    sleep: noSleep,
  });
  assert.deepEqual(results.map((r) => r.status), ['expired', 'expired']);
  assert.equal(fcm.calls + hms.calls, 0);
});
