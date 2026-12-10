import assert from "node:assert/strict";
import { before, beforeEach, describe, it } from "node:test";

import { apiCalls, requestHeaders, resetNext } from "./support/next.ts";

/**
 * Every call to the API carries W3C trace context (tracker G-73), so the
 * API, its jobs and the push service follow the same trace.
 */
let api: typeof import("../src/lib/api.ts").api;

before(async () => {
  ({ api } = await import("../src/lib/api.ts"));
});

const TRACEPARENT = /^00-([0-9a-f]{32})-([0-9a-f]{16})-01$/;

beforeEach(resetNext);

describe("trace context on API calls", () => {
  it("starts a trace when the browser's request has none", async () => {
    await api("/auth/me");

    assert.match(apiCalls[0].headers.traceparent ?? "", TRACEPARENT);
    assert.equal(apiCalls[0].headers["x-request-id"], undefined);
  });

  it("joins the incoming trace and passes Caddy's request id on, with a new span per call", async () => {
    requestHeaders.set("traceparent", "00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01");
    requestHeaders.set("x-request-id", "caddy-req-1");

    await api("/auth/me");
    await api("/auth/me");

    const [first, second] = apiCalls.map((c) => TRACEPARENT.exec(c.headers.traceparent ?? ""));
    assert.equal(first?.[1], "0af7651916cd43dd8448eb211c80319c");
    assert.equal(second?.[1], "0af7651916cd43dd8448eb211c80319c");
    assert.notEqual(first?.[2], "b7ad6b7169203331");
    assert.notEqual(first?.[2], second?.[2]);
    assert.equal(apiCalls[0].headers["x-request-id"], "caddy-req-1");
  });

  it("ignores a malformed incoming trace or request id", async () => {
    requestHeaders.set("traceparent", "00-00000000000000000000000000000000-b7ad6b7169203331-01");
    requestHeaders.set("x-request-id", "not an id; drop table");

    await api("/auth/me");

    const match = TRACEPARENT.exec(apiCalls[0].headers.traceparent ?? "");
    assert.ok(match);
    assert.notEqual(match[1], "0".repeat(32));
    assert.equal(apiCalls[0].headers["x-request-id"], undefined);
  });
});
