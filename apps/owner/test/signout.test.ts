import assert from "node:assert/strict";
import { before, beforeEach, describe, it } from "node:test";

import { apiCalls, cookieJar, resetNext } from "./support/next.ts";

/**
 * Another website cannot end someone's session by sending their browser to
 * /signout (security review L3): a GET needs the proof the portal's own
 * redirect carries; scripts use a POST from the portal's own pages.
 */
type Route = typeof import("../src/app/signout/route.ts");
type Proof = typeof import("../src/lib/signout-proof.ts");

let GET: Route["GET"];
let POST: Route["POST"];
let NextRequest: typeof import("next/server").NextRequest;
let signoutUrl: Proof["signoutUrl"];
let proofMatches: Proof["proofMatches"];

before(async () => {
  ({ GET, POST } = await import("../src/app/signout/route.ts"));
  ({ NextRequest } = await import("next/server"));
  ({ signoutUrl, proofMatches } = await import("../src/lib/signout-proof.ts"));
});

const COOKIE = "tastylife_owner_session";
const origin = "https://portal.test";

/** The response tells the browser to drop the session cookie. */
function dropsCookie(response: Response): boolean {
  return (response.headers.get("set-cookie") ?? "").includes(`${COOKIE}=;`);
}

function request(path: string, init: { method?: string; headers?: Record<string, string> } = {}) {
  return new NextRequest(new URL(path, origin), { method: init.method ?? "GET", headers: { host: "portal.test", ...init.headers } });
}

describe("signing out", () => {
  beforeEach(() => {
    resetNext();
    cookieJar.set(COOKIE, { value: "token-123" });
  });

  it("a plain link from another site does not end the session", async () => {
    const response = await GET(request("/signout?reason=expired"));

    assert.equal(new URL(response.headers.get("location")!).pathname, "/");
    assert.equal(dropsCookie(response), false);
    assert.equal(apiCalls.filter((call) => call.path === "/auth/logout").length, 0);
  });

  it("a wrong proof does not either", async () => {
    const response = await GET(request("/signout?reason=expired&proof=00000000000000000000000000000000"));

    assert.equal(dropsCookie(response), false);
    assert.equal(apiCalls.filter((call) => call.path === "/auth/logout").length, 0);
  });

  it("the portal's own redirect ends it", async () => {
    const response = await GET(request(signoutUrl("expired", "token-123")));

    assert.equal(new URL(response.headers.get("location")!).pathname, "/login");
    assert.ok(dropsCookie(response));
    assert.equal(apiCalls.filter((call) => call.path === "/auth/logout").length, 1);
  });

  it("a POST from the portal's own page ends it; from another site it is refused", async () => {
    const refused = await POST(request("/signout", { method: "POST", headers: { origin: "https://evil.test" } }));
    assert.equal(refused.status, 403);
    assert.equal(apiCalls.length, 0);

    const done = await POST(request("/signout", { method: "POST", headers: { origin } }));
    assert.equal(new URL(done.headers.get("location")!).pathname, "/login");
    assert.ok(dropsCookie(done));
  });

  it("the proof belongs to one token", () => {
    const url = new URL(signoutUrl("denied", "token-123"), origin);
    assert.ok(proofMatches(url.searchParams.get("proof"), "token-123"));
    assert.equal(proofMatches(url.searchParams.get("proof"), "token-456"), false);
    assert.equal(proofMatches(null, "token-123"), false);
  });
});
