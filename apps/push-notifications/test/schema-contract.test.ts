import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { createRequire } from 'node:module';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import type { ErrorObject, ValidateFunction } from 'ajv';
import { InvalidMessage, parseNotification, type Notification } from '../src/contract.ts';
import { deliver } from '../src/deliver.ts';
import { silentLogger } from '../src/log.ts';
import type { Sender } from '../src/senders/types.ts';

/*
 * This service's side of the message contracts (audits G-88, G-95).
 *
 * docs/events holds the JSON Schemas the API checks what it writes against
 * (apps/api/tests/Feature/Events). Here the same files are checked against
 * this service: its parser must accept what the schema allows and refuse
 * what it forbids, and the results it writes must follow theirs. Ajv is a
 * full JSON Schema implementation, so this also cross-checks the API's
 * smaller checker.
 */

const require = createRequire(import.meta.url);
interface AjvInstance {
  addSchema(schema: object): AjvInstance;
  getSchema(id: string): ValidateFunction | undefined;
}
const Ajv2020 = require('ajv/dist/2020').default as new (options: object) => AjvInstance;
const addFormats = require('ajv-formats').default as (ajv: AjvInstance) => void;

const dir = fileURLToPath(new URL('../../../docs/events/', import.meta.url));
const BASE = 'https://schemas.tastylife.cd/events/';
const files = readdirSync(dir).filter((f) => f.endsWith('.schema.json')).sort();
const load = (file: string) => JSON.parse(readFileSync(dir + file, 'utf8')) as Record<string, any>;

const ajv = new Ajv2020({ strict: true, allErrors: true });
addFormats(ajv);
for (const file of files) ajv.addSchema(load(file));

const validator = (file: string): ValidateFunction => {
  const v = ajv.getSchema(BASE + file);
  assert.ok(v, `${file} did not compile`);
  return v;
};
const explain = (errors: ErrorObject[] | null | undefined) => JSON.stringify(errors ?? []);

const notificationSchema = load('push.notification.v1.schema.json');
const validNotification = validator('push.notification.v1.schema.json');
const validResult = validator('push.result.v1.schema.json');
const example = (name: string) => JSON.parse(readFileSync(`${dir}examples/${name}.json`, 'utf8'));

const parses = (value: unknown): boolean => {
  try {
    parseNotification(JSON.stringify(value));
    return true;
  } catch (e) {
    assert.ok(e instanceof InvalidMessage, String(e));
    return false;
  }
};

/*
 * Where the parser is deliberately more forgiving than the schema: it reads
 * a missing data as {} and a missing or odd platform as "unknown", because neither
 * is needed to send. The API must still send both (the schema requires them,
 * and the API's test checks it).
 */
const TOLERATED = new Set(['data', 'deliveries[].platform']);

test('every schema compiles under a full JSON Schema implementation, strictly', () => {
  for (const file of files) validator(file);
  assert.ok(files.includes('push.notification.v1.schema.json'));
});

test('the example notification follows its schema and is read as written', () => {
  const message = example('push.notification.v1');
  assert.ok(validNotification(message), explain(validNotification.errors));

  const parsed = parseNotification(JSON.stringify(message));
  assert.deepEqual(parsed, message);
  // The parser returns exactly the fields the schema defines, no more, no fewer.
  assert.deepEqual(Object.keys(parsed).sort(), Object.keys(notificationSchema.properties).sort());
  assert.deepEqual(
    Object.keys(parsed.deliveries[0]!).sort(),
    Object.keys(notificationSchema.properties.deliveries.items.properties).sort(),
  );
});

test('whatever the schema refuses for a missing or mistyped field, the parser refuses too', () => {
  const base = example('push.notification.v1') as Notification & Record<string, unknown>;
  const mismatches: string[] = [];

  const check = (label: string, broken: unknown) => {
    const schemaOk = validNotification(broken);
    const parserOk = parses(broken);
    if (!schemaOk && parserOk && !TOLERATED.has(label.replace(' (wrong type)', ''))) mismatches.push(`${label}: schema refuses, parser accepts`);
    if (schemaOk && !parserOk) mismatches.push(`${label}: schema accepts, parser refuses`);
  };

  for (const field of notificationSchema.required as string[]) {
    const { [field]: _, ...rest } = base;
    check(field, rest);
    check(`${field} (wrong type)`, { ...base, [field]: field === 'deliveries' ? 'none' : 12345 });
  }
  for (const field of notificationSchema.properties.deliveries.items.required as string[]) {
    const { [field]: _, ...rest } = base.deliveries[0] as unknown as Record<string, unknown>;
    check(`deliveries[].${field}`, { ...base, deliveries: [rest] });
    check(`deliveries[].${field} (wrong type)`, { ...base, deliveries: [{ ...base.deliveries[0], [field]: field === 'device_id' ? 'one' : 12345 }] });
  }
  check('schema version', { ...base, schema: 2 });
  check('app', { ...base, app: 'owner' });
  check('service', { ...base, deliveries: [{ ...base.deliveries[0], service: 'apns' }] });
  check('token length', { ...base, deliveries: [{ ...base.deliveries[0], token: 'x'.repeat(513) }] });

  assert.deepEqual(mismatches, []);
});

test('the results this service writes follow their schema, the API reads them', async () => {
  const fixed = () => Date.parse('2026-12-03T10:00:00Z');
  const sender = (status: 'delivered' | 'unregistered' | 'failed'): Sender => ({
    name: status,
    async send() {
      return status === 'delivered' ? { status, reference: 'projects/x/messages/1' } : status === 'unregistered' ? { status, error: 'UNREGISTERED' } : { status, error: 'Bad request' };
    },
  });

  const message = parseNotification(JSON.stringify(example('push.notification.v1')));
  for (const outcome of ['delivered', 'unregistered', 'failed'] as const) {
    const results = await deliver(message, { senders: { fcm: sender(outcome), hms: sender(outcome) }, log: silentLogger, retryDelaysMs: [], now: fixed });
    for (const r of results) assert.ok(validResult(JSON.parse(JSON.stringify(r))), `${outcome}: ${explain(validResult.errors)}`);
  }

  const expired = await deliver({ ...message, expires_at: '2026-12-03T09:00:00Z' }, { senders: { fcm: sender('delivered'), hms: sender('delivered') }, log: silentLogger, now: fixed });
  for (const r of expired) assert.ok(validResult(JSON.parse(JSON.stringify(r))), explain(validResult.errors));

  assert.ok(validResult(example('push.result.v1')), explain(validResult.errors));
});

test('every schema is described in docs/events/README.md', () => {
  const readme = readFileSync(dir + 'README.md', 'utf8');
  for (const file of files) assert.ok(readme.includes(file), `${file} is missing from the README`);
});
