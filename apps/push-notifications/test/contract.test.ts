import assert from 'node:assert/strict';
import { test } from 'node:test';
import { InvalidMessage, parseNotification } from '../src/contract.ts';
import { notification } from './helpers.ts';

test('a well-formed notification is read as sent', () => {
  const n = notification();
  assert.deepEqual(parseNotification(Buffer.from(JSON.stringify(n))), n);
});

test('data values become strings, as both providers require', () => {
  const n = parseNotification(JSON.stringify({ ...notification(), data: { count: 3, ok: true } }));
  assert.deepEqual(n.data, { count: '3', ok: 'true' });
});

test('malformed messages are refused with a reason', () => {
  const bad = (v: unknown) => assert.throws(() => parseNotification(JSON.stringify(v)), InvalidMessage);
  assert.throws(() => parseNotification('not json'), InvalidMessage);
  assert.throws(() => parseNotification(null), InvalidMessage);
  bad({ ...notification(), schema: 2 });
  bad({ ...notification(), app: 'owner' });
  bad({ ...notification(), expires_at: 'soon' });
  bad({ ...notification(), deliveries: [{ ...notification().deliveries[0], service: 'webpush' }] });
  bad({ ...notification(), deliveries: [{ ...notification().deliveries[0], token: '' }] });
  bad({ ...notification(), deliveries: [{ ...notification().deliveries[0], token: 'x'.repeat(513) }] });
  bad({ ...notification(), deliveries: [{ ...notification().deliveries[0], device_id: '1' }] });
});

test('an iPhone Live Activity delivery (service apns) is read', () => {
  const n = notification({ deliveries: [{ ...notification().deliveries[0]!, service: 'apns' }] });
  assert.equal(parseNotification(JSON.stringify(n)).deliveries[0]!.service, 'apns');
});
