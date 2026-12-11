import assert from "node:assert/strict";
import { before, beforeEach, describe, it, mock } from "node:test";

import { apiAnswers, apiCalls, cookieJar, resetNext } from "./support/next.ts";

/**
 * Live updates (tracker G-20): the operations pages reload as soon as the
 * live-update server says something moved, and still on a timer, more slowly.
 */
type Live = typeof import("../src/lib/live.ts");
type Route = typeof import("../src/app/live/auth/route.ts");
type Actions = typeof import("../src/lib/live-actions.ts");

let live: Live;
let POST: Route["POST"];
let liveSocket: Actions["liveSocket"];
let NextRequest: typeof import("next/server").NextRequest;

before(async () => {
  live = await import("../src/lib/live.ts");
  ({ POST } = await import("../src/app/live/auth/route.ts"));
  ({ liveSocket } = await import("../src/lib/live-actions.ts"));
  ({ NextRequest } = await import("next/server"));
});

const feed = {
  channels: ["private-user.4", "private-branch.7", "private-operations", "private-operations"],
  socket: { key: "live-key", path: "/app/live-key", url: null },
};

describe("where to listen", () => {
  it("uses the console's public socket address and keeps only the operations channel", () => {
    const config = live.liveConfig(feed, "wss://api.example.com/");

    assert.deepEqual(config, {
      key: "live-key",
      url: "wss://api.example.com/app/live-key",
      channels: ["private-operations"],
    });
  });

  it("falls back to the address the API gives, and to nothing", () => {
    const withUrl = { ...feed, socket: { ...feed.socket, url: "wss://live.example.com/app/live-key" } };
    assert.equal(live.liveConfig(withUrl, undefined)?.url, "wss://live.example.com/app/live-key");

    // No address anywhere: the console keeps reloading on its timer.
    assert.equal(live.liveConfig(feed, undefined), null);
    assert.equal(live.liveConfig(feed, "  "), null);
    // Not a socket address.
    assert.equal(live.liveConfig(feed, "https://api.example.com"), null);
  });

  it("is off when the API offers no socket or no channel the console needs", () => {
    assert.equal(live.liveConfig({ ...feed, socket: null }, "wss://api.example.com"), null);
    assert.equal(live.liveConfig({ ...feed, channels: ["private-user.4"] }, "wss://api.example.com"), null);
    assert.equal(live.liveConfig(null, "wss://api.example.com"), null);
  });

  it("turns the address into pusher-js settings", () => {
    const options = live.socketOptions({ key: "k1", url: "wss://api.example.com/app/k1", channels: [] });
    assert.equal(options.wsHost, "api.example.com");
    assert.equal(options.wssPort, 443);
    assert.equal(options.forceTLS, true);
    assert.equal(options.wsPath, "");
    assert.deepEqual(options.enabledTransports, ["wss"]);
    assert.deepEqual(options.channelAuthorization, { endpoint: "/live/auth", transport: "ajax" });

    const local = live.socketOptions({ key: "k1", url: "ws://localhost:8085/realtime/app/k1", channels: [] });
    assert.equal(local.wsPort, 8085);
    assert.equal(local.forceTLS, false);
    assert.equal(local.wsPath, "/realtime");
    assert.deepEqual(local.enabledTransports, ["ws"]);
  });
});

describe("how often the console still reloads", () => {
  it("reloads less often while the socket works, never stops", () => {
    assert.equal(live.refreshDelay(false), 10_000);
    assert.equal(live.refreshDelay(true), 60_000);
  });

  it("acts on order and delivery changes, not on everything", () => {
    assert.ok(live.concernsOperations("order.changed"));
    assert.ok(live.concernsOperations("delivery.assigned"));
    assert.equal(live.concernsOperations("promotion.state_changed"), false);
  });

  it("handles one change once, though a reconnect hears it twice", () => {
    const fresh = live.eventDeduper(2);
    assert.equal(fresh("a"), true);
    assert.equal(fresh("a"), false);
    assert.equal(fresh("b"), true);
    assert.equal(fresh("c"), true);
    // Bounded: the oldest is forgotten.
    assert.equal(fresh("a"), true);
    // An event without an id is never dropped.
    assert.equal(fresh(undefined), true);
    assert.equal(fresh(undefined), true);
  });

  it("makes one reload of many changes arriving together", () => {
    mock.timers.enable({ apis: ["setTimeout"] });
    try {
      let runs = 0;
      const soon = live.coalesce(() => runs++, 500);
      soon.trigger();
      soon.trigger();
      soon.trigger();
      mock.timers.tick(499);
      assert.equal(runs, 0);
      mock.timers.tick(1);
      assert.equal(runs, 1);

      soon.trigger();
      soon.cancel();
      mock.timers.tick(1000);
      assert.equal(runs, 1);
    } finally {
      mock.timers.reset();
    }
  });
});

describe("asking the API where to listen", () => {
  beforeEach(() => {
    resetNext();
    cookieJar.set("tastylife_admin_session", { value: "token-123" });
  });

  it("reads the socket from the event feed with the session, and gives the browser no token", async () => {
    process.env.TASTYLIFE_SOCKET_URL = "wss://api.example.com";
    apiAnswers(() => ({ body: { data: feed } }));
    try {
      const config = await liveSocket();

      assert.equal(apiCalls[0]?.path, "/events?limit=1");
      assert.equal(apiCalls[0]?.headers.authorization, "Bearer token-123");
      assert.equal(config?.url, "wss://api.example.com/app/live-key");
      assert.ok(!JSON.stringify(config).includes("token-123"));
    } finally {
      delete process.env.TASTYLIFE_SOCKET_URL;
    }
  });

  it("is null when the API cannot be asked", async () => {
    apiAnswers(() => ({ status: 503, body: { error: { code: "SERVICE_UNAVAILABLE", message: "down" } } }));
    assert.equal(await liveSocket(), null);
  });
});

describe("joining a private channel", () => {
  const origin = "https://portal.test";

  function request(body: string, headers: Record<string, string> = { origin }) {
    return new NextRequest(new URL("/live/auth", origin), {
      method: "POST",
      headers: { host: "portal.test", "content-type": "application/x-www-form-urlencoded", ...headers },
      body,
    });
  }

  beforeEach(() => {
    resetNext();
    cookieJar.set("tastylife_admin_session", { value: "token-123" });
  });

  it("asks the API with the session token, and returns only the signature", async () => {
    apiAnswers(() => ({ body: { auth: "live-key:signature", extra: "not passed on" } }));

    const response = await POST(request("socket_id=1234.5678&channel_name=private-operations"));

    assert.equal(response.status, 200);
    assert.deepEqual(await response.json(), { auth: "live-key:signature" });
    assert.equal(apiCalls.length, 1);
    assert.equal(apiCalls[0]!.path, "/broadcasting/auth");
    assert.equal(apiCalls[0]!.headers.authorization, "Bearer token-123");
    assert.deepEqual(apiCalls[0]!.body, { socket_id: "1234.5678", channel_name: "private-operations" });
  });

  it("passes on the API's refusal", async () => {
    apiAnswers(() => ({ status: 403, body: {} }));

    const response = await POST(request("socket_id=1234.5678&channel_name=private-operations"));
    assert.equal(response.status, 403);
  });

  it("refuses another site, a signed-out browser and channels the console never needs", async () => {
    const elsewhere = await POST(request("socket_id=1.2&channel_name=private-operations", { origin: "https://evil.test" }));
    assert.equal(elsewhere.status, 403);

    const noOrigin = await POST(request("socket_id=1.2&channel_name=private-operations", {}));
    assert.equal(noOrigin.status, 403);

    const branch = await POST(request("socket_id=1.2&channel_name=private-branch.7"));
    assert.equal(branch.status, 403);

    const badSocket = await POST(request("socket_id=abc&channel_name=private-operations"));
    assert.equal(badSocket.status, 403);

    cookieJar.clear();
    const signedOut = await POST(request("socket_id=1.2&channel_name=private-operations"));
    assert.equal(signedOut.status, 401);

    assert.equal(apiCalls.length, 0);
  });
});
