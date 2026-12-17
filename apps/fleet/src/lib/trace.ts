import { randomBytes } from "node:crypto";
import { headers } from "next/headers";
import { cache } from "react";

/**
 * W3C trace context on every call to the API (tracker G-73).
 *
 * One page or action of the portal is one trace: every API call it makes
 * carries the same trace id, each with a span id of its own, so the API's
 * logs, the jobs and Kafka messages it starts and the push service all
 * follow the same id - and, with Sentry tracing on, one trace shows the
 * whole path. A traceparent already on the browser's request (from a proxy
 * in front) is joined rather than replaced. Caddy's X-Request-Id is passed
 * on too, so Caddy's log line and the API's share an id.
 */

const TRACEPARENT = /^00-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})$/;
const REQUEST_ID = /^[A-Za-z0-9-]{1,64}$/;
const ZERO_TRACE = "0".repeat(32);

type Incoming = { traceId: string; flags: string; requestId?: string };

/** Once per incoming request (React's cache), so all its calls share one trace. */
const incoming = cache(async (): Promise<Incoming> => {
  let parent = "";
  let requestId = "";

  try {
    const h = await headers();
    parent = (h.get("traceparent") ?? "").trim().toLowerCase();
    requestId = (h.get("x-request-id") ?? "").trim();
  } catch {
    // Outside a request (build time): a trace of its own.
  }

  const match = TRACEPARENT.exec(parent);
  const joined = match && match[1] !== ZERO_TRACE ? { traceId: match[1]!, flags: match[3]! } : null;

  return {
    traceId: joined?.traceId ?? randomBytes(16).toString("hex"),
    flags: joined?.flags ?? "01",
    ...(REQUEST_ID.test(requestId) ? { requestId } : {}),
  };
});

/** The headers for one API call: the request's trace, a new span. */
export async function traceHeaders(): Promise<Record<string, string>> {
  const { traceId, flags, requestId } = await incoming();

  return {
    traceparent: `00-${traceId}-${randomBytes(8).toString("hex")}-${flags}`,
    ...(requestId ? { "X-Request-Id": requestId } : {}),
  };
}
