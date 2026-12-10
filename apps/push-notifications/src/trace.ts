import { randomBytes } from 'node:crypto';

/**
 * The API's request id and W3C trace context, carried as Kafka headers
 * (audit G-73; docs/events/README.md, "Headers"). This service logs the
 * request id with everything it does for a message and copies both onto the
 * results it writes, so one id follows a notification from the API request
 * that caused it to the phone and back.
 */
export interface Trace {
  requestId?: string;
  traceparent?: string;
}

const REQUEST_ID = /^[A-Za-z0-9-]{1,64}$/;
const TRACEPARENT = /^00-[0-9a-f]{32}-[0-9a-f]{16}-[0-9a-f]{2}$/;

type RawHeaders = Record<string, unknown> | undefined | null;

const text = (value: unknown): string | undefined => {
  const v = Array.isArray(value) ? value[value.length - 1] : value;
  if (typeof v === 'string') return v;
  if (v instanceof Uint8Array) return Buffer.from(v).toString('utf8');
  return undefined;
};

/** Reads the trace from a message's headers; anything malformed is dropped. */
export function readTrace(headers: RawHeaders): Trace {
  const trace: Trace = {};
  for (const [name, value] of Object.entries(headers ?? {})) {
    const v = text(value);
    if (v === undefined) continue;
    const key = name.toLowerCase();
    if (key === 'x-request-id' && REQUEST_ID.test(v)) trace.requestId = v;
    if (key === 'traceparent' && TRACEPARENT.test(v)) trace.traceparent = v;
  }
  return trace;
}

/** The headers to put on a message written for the same work. */
export function traceHeaders(trace: Trace): Record<string, string> {
  const headers: Record<string, string> = {};
  if (trace.requestId) headers['x-request-id'] = trace.requestId;
  if (trace.traceparent) headers.traceparent = trace.traceparent;
  return headers;
}

/**
 * This service's own step in the trace (tracker G-73): the same trace id,
 * a new span id, the caller's span as parent. Its traceparent goes on the
 * messages written for the work, so the API's handling of the results is
 * linked to this step rather than skipping it. Without a trace from the API,
 * a new trace starts here.
 */
export interface Span {
  traceId: string;
  spanId: string;
  parentSpanId?: string;
  /** The caller's sampling decision (the W3C "sampled" flag), when it made one. */
  sampled?: boolean;
  traceparent: string;
}

const hex = (bytes: number): string => randomBytes(bytes).toString('hex');

export function childSpan(trace: Trace): Span {
  const [, traceId, parentSpanId, flags] = trace.traceparent?.split('-') ?? [];
  const spanId = hex(8);
  if (traceId && parentSpanId && flags) {
    const sampled = (parseInt(flags, 16) & 1) === 1;
    return { traceId, spanId, parentSpanId, sampled, traceparent: `00-${traceId}-${spanId}-${flags}` };
  }
  const fresh = hex(16);
  return { traceId: fresh, spanId, traceparent: `00-${fresh}-${spanId}-01` };
}
