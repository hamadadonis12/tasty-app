import { randomUUID } from 'node:crypto';
import { hostname } from 'node:os';

/**
 * Error reports to Sentry, off unless SENTRY_DSN is set (audit G-23).
 *
 * Only what this service needs: an exception with tags (request id,
 * notification id) and the release, sent to Sentry's envelope endpoint.
 * Written here rather than adding the Sentry SDK, which brings OpenTelemetry
 * and some forty packages into a small service. Reporting never throws and
 * never waits more than a few seconds: a Sentry outage must not slow sending.
 */
export interface ErrorReporter {
  capture(error: unknown, tags?: Record<string, string | number | undefined>): Promise<void>;
  readonly enabled: boolean;
}

export const noReporter: ErrorReporter = { enabled: false, async capture() {} };

interface ParsedDsn {
  url: string;
  publicKey: string;
  dsn: string;
}

/** https://<key>@<host>/<project> → the envelope endpoint and key. */
export function parseDsn(dsn: string): ParsedDsn {
  const u = new URL(dsn);
  const project = u.pathname.replace(/^\/+|\/+$/g, '');
  if (!u.username || !project) throw new Error('SENTRY_DSN is not a Sentry DSN.');
  const path = project.split('/');
  const id = path.pop()!;
  const prefix = path.length > 0 ? `/${path.join('/')}` : '';
  return { url: `${u.protocol}//${u.host}${prefix}/api/${id}/envelope/`, publicKey: u.username, dsn };
}

export interface ReporterOptions {
  dsn: string;
  release: string;
  environment: string;
  fetch?: typeof fetch;
  timeoutMs?: number;
  onFailure?: (reason: string) => void;
}

export function sentryReporter(options: ReporterOptions): ErrorReporter {
  if (!options.dsn) return noReporter;

  const target = parseDsn(options.dsn);
  const send = options.fetch ?? fetch;
  const server = hostname();

  return {
    enabled: true,
    async capture(error, tags = {}) {
      const e = error instanceof Error ? error : new Error(String(error));
      const eventId = randomUUID().replaceAll('-', '');
      const now = new Date().toISOString();
      const event = {
        event_id: eventId,
        timestamp: now,
        platform: 'node',
        level: 'error',
        logger: 'push-notifications',
        server_name: server,
        release: options.release,
        environment: options.environment,
        tags: Object.fromEntries(Object.entries({ service: 'push-notifications', ...tags }).filter(([, v]) => v !== undefined).map(([k, v]) => [k, String(v)])),
        exception: { values: [{ type: e.name, value: e.message, stacktrace: stackOf(e) }] },
      };
      const body = [
        JSON.stringify({ event_id: eventId, sent_at: now, dsn: target.dsn }),
        JSON.stringify({ type: 'event' }),
        JSON.stringify(event),
      ].join('\n');

      try {
        const response = await send(target.url, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/x-sentry-envelope',
            'X-Sentry-Auth': `Sentry sentry_version=7, sentry_client=tastylife-push/1.0, sentry_key=${target.publicKey}`,
          },
          body,
          signal: AbortSignal.timeout(options.timeoutMs ?? 3_000),
        });
        if (!response.ok) options.onFailure?.(`Sentry answered ${response.status}.`);
      } catch (failure) {
        options.onFailure?.(failure instanceof Error ? failure.message : String(failure));
      }
    },
  };
}

/** Sentry wants frames oldest first. */
function stackOf(e: Error): { frames: Array<{ function: string; filename: string; lineno?: number; colno?: number }> } | undefined {
  if (!e.stack) return undefined;
  const frames = e.stack
    .split('\n')
    .slice(1)
    .map((line) => line.trim().match(/^at (?:(.+?) \()?(.+?):(\d+):(\d+)\)?$/))
    .filter((m): m is RegExpMatchArray => m !== null)
    .map((m) => ({ function: m[1] ?? '<anonymous>', filename: m[2]!, lineno: Number(m[3]), colno: Number(m[4]) }))
    .reverse();
  return frames.length > 0 ? { frames } : undefined;
}
