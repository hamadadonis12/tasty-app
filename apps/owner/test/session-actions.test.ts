import assert from "node:assert/strict";
import { before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, redirectOf, resetNext } from "./support/next.ts";

/**
 * Signing in, two-step included (audit OP-10), as the server actions do it:
 * what is sent to the API, which cookies are written and where the person is
 * sent. Tracker OP-19.
 */
let answerTwoFactor: typeof import("../src/lib/session.ts").answerTwoFactor;
let signIn: typeof import("../src/lib/session.ts").signIn;
let signOut: typeof import("../src/lib/session.ts").signOut;

before(async () => {
  ({ answerTwoFactor, signIn, signOut } = await import("../src/lib/session.ts"));
});

const SESSION = "tastylife_owner_session";
const CHALLENGE = "tastylife_owner_2fa";
const BROWSER = "tastylife_owner_browser";

function form(fields: Record<string, string>): FormData {
  const data = new FormData();
  for (const [key, value] of Object.entries(fields)) data.set(key, value);
  return data;
}

beforeEach(resetNext);

describe("signing in with a password", () => {
  it("asks for both fields before calling the API", async () => {
    const state = await signIn({ error: null }, form({ identifier: " ", password: "" }));

    assert.equal(apiCalls.length, 0);
    assert.match(state.error ?? "", /email|e-mail|adresse/i);
  });

  it("keeps the token in an httpOnly cookie and goes to the dashboard", async () => {
    apiAnswers(() => ({ body: { data: { token: "tok-1", user: { name: "Didier" } } } }));

    const to = await redirectOf(() => signIn({ error: null }, form({ identifier: "didier@example.cd", password: "pw" })));

    assert.equal(to, "/");
    const call = apiCalls[0];
    assert.equal(call.method, "POST");
    assert.equal(call.path, "/auth/login");
    assert.deepEqual(Object.keys(call.body as object).sort(), ["device", "device_name", "identifier", "password"]);
    // One name per browser, so a second browser does not end the first (OP-03).
    assert.match((call.body as { device_name: string }).device_name, /^owner-portal:[0-9a-f-]{36}$/);
    assert.equal(call.headers.authorization, undefined);

    assert.equal(cookieJar.get(SESSION)?.value, "tok-1");
    assert.equal(cookieJar.get(SESSION)?.options?.httpOnly, true);
  });

  it("sends this browser's own id, the same one each time (NF-150)", async () => {
    apiAnswers(() => apiError(401, "UNAUTHENTICATED", "Those details do not match our records."));

    await signIn({ error: null }, form({ identifier: "didier@example.cd", password: "nope" }));
    await signIn({ error: null }, form({ identifier: "didier@example.cd", password: "pw" }));

    const [first, second] = apiCalls.map((call) => (call.body as { device: { install_id: string; platform: string } }).device);
    assert.match(first.install_id, /^[0-9a-f-]{36}$/);
    assert.deepEqual(second, first);
    assert.equal(first.platform, "web");
    // Only the sign-in page receives it, never a script; it outlives a session.
    assert.equal(cookieJar.get(BROWSER)?.value, first.install_id);
    assert.equal(cookieJar.get(BROWSER)?.options?.httpOnly, true);
    assert.equal(cookieJar.get(BROWSER)?.options?.path, "/login");
    assert.equal(cookieJar.get(BROWSER)?.options?.maxAge, 60 * 60 * 24 * 365);
  });

  it("replaces a browser id that is not one the API would accept", async () => {
    cookieJar.set(BROWSER, { value: "x" });
    apiAnswers(() => apiError(401, "UNAUTHENTICATED", "Those details do not match our records."));

    await signIn({ error: null }, form({ identifier: "didier@example.cd", password: "nope" }));

    assert.match((apiCalls[0].body as { device: { install_id: string } }).device.install_id, /^[0-9a-f-]{36}$/);
  });

  it("shows the API's own sentence for a wrong password", async () => {
    apiAnswers(() => apiError(401, "UNAUTHENTICATED", "Those details do not match our records."));

    const state = await signIn({ error: null }, form({ identifier: "didier@example.cd", password: "nope" }));

    assert.equal(state.error, "Those details do not match our records.");
    assert.equal(cookieJar.has(SESSION), false);
  });
});

describe("two-step sign-in (OP-10)", () => {
  it("a password that earns a challenge asks for the code and starts no session", async () => {
    apiAnswers(() => ({ body: { data: { two_factor_required: true, challenge: "ch-1" } } }));

    const state = await signIn({ error: null }, form({ identifier: "didier@example.cd", password: "pw" }));

    assert.deepEqual(state, { error: null, needsCode: true });
    assert.equal(cookieJar.has(SESSION), false);
    assert.equal(cookieJar.get(CHALLENGE)?.value, "ch-1");
    // Only for the sign-in page, and only as long as the server allows.
    assert.equal(cookieJar.get(CHALLENGE)?.options?.path, "/login");
    assert.equal(cookieJar.get(CHALLENGE)?.options?.maxAge, 300);
    assert.equal(cookieJar.get(CHALLENGE)?.options?.httpOnly, true);
  });

  it("the right code exchanges the challenge for a session", async () => {
    cookieJar.set(CHALLENGE, { value: "ch-1" });
    apiAnswers(() => ({ body: { data: { token: "tok-2" } } }));

    const to = await redirectOf(() => answerTwoFactor({ error: null, needsCode: true }, form({ code: " 123456 " })));

    assert.equal(to, "/");
    assert.deepEqual(apiCalls[0].body, { challenge: "ch-1", code: "123456", device: { install_id: cookieJar.get(BROWSER)?.value, platform: "web" } });
    assert.equal(apiCalls[0].path, "/auth/login/two-factor");
    assert.equal(cookieJar.get(SESSION)?.value, "tok-2");
    assert.equal(cookieJar.has(CHALLENGE), false);
  });

  it("a wrong code says which field and keeps the code step", async () => {
    cookieJar.set(CHALLENGE, { value: "ch-1" });
    apiAnswers(() => apiError(422, "VALIDATION_FAILED", "The given data was invalid.", { code: ["That code is not correct."] }));

    const state = await answerTwoFactor({ error: null, needsCode: true }, form({ code: "000000" }));

    assert.deepEqual(state, { error: "That code is not correct.", needsCode: true });
    assert.equal(cookieJar.get(CHALLENGE)?.value, "ch-1");
  });

  it("an expired challenge goes back to the password", async () => {
    cookieJar.set(CHALLENGE, { value: "ch-1" });
    apiAnswers(() => apiError(401, "UNAUTHENTICATED", "This sign-in has expired. Enter your password again."));

    const to = await redirectOf(() => answerTwoFactor({ error: null, needsCode: true }, form({ code: "123456" })));

    assert.equal(to, "/login?expired=1");
    assert.equal(cookieJar.has(CHALLENGE), false);
  });

  it("no challenge cookie at all goes back to the password", async () => {
    const to = await redirectOf(() => answerTwoFactor({ error: null, needsCode: true }, form({ code: "123456" })));

    assert.equal(to, "/login?expired=1");
    assert.equal(apiCalls.length, 0);
  });

  it("an empty code is not sent", async () => {
    cookieJar.set(CHALLENGE, { value: "ch-1" });

    const state = await answerTwoFactor({ error: null, needsCode: true }, form({ code: "  " }));

    assert.equal(state.needsCode, true);
    assert.ok(state.error);
    assert.equal(apiCalls.length, 0);
  });
});

describe("signing out", () => {
  it("ends the token on the server too, and forgets the branch", async () => {
    cookieJar.set(SESSION, { value: "tok-1" });
    cookieJar.set("tastylife_owner_branch", { value: "b-1" });

    const to = await redirectOf(() => signOut());

    assert.equal(to, "/login");
    assert.equal(apiCalls[0].path, "/auth/logout");
    assert.equal(apiCalls[0].headers.authorization, "Bearer tok-1");
    assert.equal(cookieJar.size, 0);
  });

  it("still signs this browser out when the API cannot be reached", async () => {
    cookieJar.set(SESSION, { value: "tok-1" });
    apiAnswers(() => {
      throw new TypeError("fetch failed");
    });

    assert.equal(await redirectOf(() => signOut()), "/login");
    assert.equal(cookieJar.has(SESSION), false);
  });
});
