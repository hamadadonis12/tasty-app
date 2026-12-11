import assert from "node:assert/strict";
import { before, beforeEach, describe, it, mock } from "node:test";

import { apiAnswers, apiCalls, cookieJar, resetNext } from "./support/next.ts";

/**
 * Live updates (tracker G-20): the kitchen hears of a new order from the
 * live-update server at once, and still checks on its own, more slowly.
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
  channels: ["private-user.4", "private-customer.9", "private-restaurant.2", "private-branch.7", "private-branch.7"],
  socket: { key: "live-key", path: "/app/live-key", url: null },
};

describe("where to listen", () => {
  it("uses the portal's public socket address and keeps only the kitchen's channels", () => {
    const config = live.liveConfig(feed, "wss://api.example.com/");

    assert.deepEqual(config, {
      key: "live-key",
      url: "wss://api.example.com/app/live-key",
      channels: ["private-restaurant.2", "private-branch.7"],
    });
  });

  it("falls back to the address the API gives, and to nothing", () => {
    const withUrl = { ...feed, socket: { ...feed.socket, url: "wss://live.example.com/app/live-key" } };
    assert.equal(live.liveConfig(withUrl, undefined)?.url, "wss://live.example.com/app/live-key");

    // No address anywhere: the portal keeps checking on its timer.
    assert.equal(live.liveConfig(feed, undefined), null);
    assert.equal(live.liveConfig(feed, "  "), null);
    // Not a socket address.
    assert.equal(live.liveConfig(feed, "https://api.example.com"), null);
  });

  it("is off when the API offers no socket or no channel this portal needs", () => {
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

describe("how often the kitchen still checks", () => {
  it("checks less often while the socket works, never stops", () => {
    assert.equal(live.pollDelay(true, false), 8_000);
    assert.equal(live.pollDelay(false, false), 30_000);
    assert.equal(live.pollDelay(true, true), 30_000);
    assert.equal(live.pollDelay(false, true), 60_000);
  });

  it("acts on order changes, not on everything", () => {
    assert.ok(live.concernsOrders("order.changed"));
    assert.ok(live.concernsOrders("delivery.stage_changed"));
    assert.equal(live.concernsOrders("promotion.state_changed"), false);
  });

  it("handles one change once, though it arrives on the restaurant's and the branch's channel", () => {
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

  it("makes one check of many changes arriving together", () => {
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
    cookieJar.set("tastylife_owner_session", { value: "token-123" });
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
    cookieJar.set("tastylife_owner_session", { value: "token-123" });
  });

  it("asks the API with the session token, and returns only the signature", async () => {
    apiAnswers(() => ({ body: { auth: "live-key:signature", extra: "not passed on" } }));

    const response = await POST(request("socket_id=1234.5678&channel_name=private-branch.7"));

    assert.equal(response.status, 200);
    assert.deepEqual(await response.json(), { auth: "live-key:signature" });
    assert.equal(apiCalls.length, 1);
    assert.equal(apiCalls[0]!.path, "/broadcasting/auth");
    assert.equal(apiCalls[0]!.headers.authorization, "Bearer token-123");
    assert.deepEqual(apiCalls[0]!.body, { socket_id: "1234.5678", channel_name: "private-branch.7" });
  });

  it("passes on the API's refusal", async () => {
    apiAnswers(() => ({ status: 403, body: {} }));

    const response = await POST(request("socket_id=1234.5678&channel_name=private-branch.8"));
    assert.equal(response.status, 403);
  });

  it("refuses another site, a signed-out browser and channels the kitchen never needs", async () => {
    const elsewhere = await POST(request("socket_id=1.2&channel_name=private-branch.7", { origin: "https://evil.test" }));
    assert.equal(elsewhere.status, 403);

    const noOrigin = await POST(request("socket_id=1.2&channel_name=private-branch.7", {}));
    assert.equal(noOrigin.status, 403);

    const customer = await POST(request("socket_id=1.2&channel_name=private-customer.9"));
    assert.equal(customer.status, 403);

    const badSocket = await POST(request("socket_id=abc&channel_name=private-branch.7"));
    assert.equal(badSocket.status, 403);

    cookieJar.clear();
    const signedOut = await POST(request("socket_id=1.2&channel_name=private-branch.7"));
    assert.equal(signedOut.status, 401);

    assert.equal(apiCalls.length, 0);
  });
});
