import assert from "node:assert/strict";
import { before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, redirectOf, requestHeaders, resetNext, revalidated } from "./support/next.ts";

/**
 * The fleet portal's server actions, as a dispatcher or owner uses them:
 * what is sent to the API, what the screen is told, and which pages are
 * refreshed. Run against stand-ins for Next.js and the API.
 */
type Actions = typeof import("../src/lib/actions.ts");
type Session = typeof import("../src/lib/session.ts");
let actions: Actions;
let session: Session;

before(async () => {
  actions = await import("../src/lib/actions.ts");
  session = await import("../src/lib/session.ts");
});

const SESSION = "tastylife_fleet_session";

function form(fields: Record<string, string>): FormData {
  const data = new FormData();
  for (const [key, value] of Object.entries(fields)) data.set(key, value);
  return data;
}

beforeEach(() => {
  resetNext();
  requestHeaders.set("accept-language", "en");
  cookieJar.set(SESSION, { value: "tok-fleet" });
});

describe("signing in", () => {
  beforeEach(() => cookieJar.delete(SESSION));

  it("asks for both fields before calling the API", async () => {
    const state = await session.signIn({ error: null }, form({ identifier: "", password: "" }));
    assert.equal(apiCalls.length, 0);
    assert.equal(state.error, "Enter your email or phone and your password.");
  });

  it("keeps the token in an httpOnly cookie once the account is a fleet login", async () => {
    apiAnswers((call) => (call.path === "/auth/login" ? { body: { data: { token: "tok-1" } } } : { body: { data: { fleet: { name: "Kin Express" } } } }));

    const to = await redirectOf(() => session.signIn({ error: null }, form({ identifier: "boss@kin.cd", password: "pw" })));

    assert.equal(to, "/");
    assert.equal(apiCalls[0].path, "/auth/login");
    assert.match((apiCalls[0].body as { device_name: string }).device_name, /^fleet-portal:[0-9a-f-]{36}$/);
    assert.equal(apiCalls[1].path, "/fleet/me");
    assert.equal(apiCalls[1].headers.authorization, "Bearer tok-1");
    assert.equal(cookieJar.get(SESSION)?.value, "tok-1");
    assert.equal(cookieJar.get(SESSION)?.options?.httpOnly, true);
  });

  it("turns away a login that is not a fleet's, and ends that token at once", async () => {
    apiAnswers((call) => {
      if (call.path === "/auth/login") return { body: { data: { token: "tok-restaurant" } } };
      if (call.path === "/fleet/me") return apiError(403, "FORBIDDEN", "This account is not part of a fleet.");
      return { body: { data: null } };
    });

    const state = await session.signIn({ error: null }, form({ identifier: "chef@resto.cd", password: "pw" }));

    assert.equal(state.error, "This account is not part of a fleet.");
    assert.equal(cookieJar.has(SESSION), false);
    assert.equal(apiCalls.at(-1)?.path, "/auth/logout");
    assert.equal(apiCalls.at(-1)?.headers.authorization, "Bearer tok-restaurant");
  });

  it("asks for the two-step code when the account has one, without keeping a session", async () => {
    apiAnswers(() => ({ body: { data: { two_factor_required: true, challenge: "ch-1" } } }));

    const state = await session.signIn({ error: null }, form({ identifier: "boss@kin.cd", password: "pw" }));

    assert.equal(state.needsCode, true);
    assert.equal(cookieJar.has(SESSION), false);
    assert.equal(cookieJar.get("tastylife_fleet_2fa")?.value, "ch-1");
  });

  it("says the API's own sentence for wrong details", async () => {
    apiAnswers(() => apiError(401, "UNAUTHENTICATED", "Those details do not match our records."));
    const state = await session.signIn({ error: null }, form({ identifier: "boss@kin.cd", password: "nope" }));
    assert.equal(state.error, "Those details do not match our records.");
  });
});

describe("drivers", () => {
  it("portal redesign: adds a driver by name, phone and vehicle; one with no app yet waits to sign up", async () => {
    apiAnswers(() => ({ status: 201, body: { data: { joined: false, invite: { id: "i-1" } } } }));

    const result = await actions.inviteDriver({ name: "Trésor Kabeya", phone: "+243815540193", vehicle_type: "moto", plate: "" }, "key-9");

    assert.equal(result.ok, true);
    assert.equal(result.joined, false);
    assert.match(result.message ?? "", /Trésor Kabeya is added\. They join your company as soon as they sign up/);
    assert.equal(apiCalls[0].path, "/fleet/driver-invites");
    assert.deepEqual(apiCalls[0].body, { name: "Trésor Kabeya", phone: "+243815540193", vehicle_type: "moto", plate: null });
    assert.equal(apiCalls[0].headers["idempotency-key"], "key-9");
    assert.ok(revalidated.includes("/drivers"));
  });

  it("portal redesign: someone already signed up joins at once, with their id for the papers step", async () => {
    apiAnswers(() => ({ status: 201, body: { data: { joined: true, driver_id: "d-7", name: "Jean Mbala" } } }));

    const result = await actions.inviteDriver({ name: "Jean", phone: "+243810000001", vehicle_type: "car", plate: "KN 1" }, "key-10");

    assert.deepEqual(result, { ok: true, joined: true, driverId: "d-7", message: "Jean Mbala is in your company." });
  });

  it("portal redesign: says why an add was refused, and takes back a waiting driver", async () => {
    apiAnswers(() => apiError(422, "VALIDATION_FAILED", "Invalid", { phone: ["Another delivery company already added this driver."] }));
    const refused = await actions.inviteDriver({ name: "Jean", phone: "+243810000001", vehicle_type: "moto", plate: "" }, "key-11");
    assert.deepEqual(refused, { ok: false, message: "Another delivery company already added this driver." });

    resetNext();
    requestHeaders.set("accept-language", "en");
    cookieJar.set(SESSION, { value: "tok-fleet" });
    apiAnswers(() => ({ status: 200, body: { data: null } }));
    const removed = await actions.cancelInvite("i-1");
    assert.deepEqual(removed, { ok: true, message: "Removed." });
    assert.equal(apiCalls[0].method, "DELETE");
    assert.equal(apiCalls[0].path, "/fleet/driver-invites/i-1");
  });

  it("portal redesign: sends a driver's paper as a file upload, without an empty date", async () => {
    apiAnswers(() => ({ status: 201, body: { data: { id: "doc-1", status: "pending" } } }));
    const data = new FormData();
    data.set("type", "licence");
    data.set("file", new Blob(["x"], { type: "image/jpeg" }), "licence.jpg");
    data.set("expires_on", "");

    const result = await actions.sendPaper("d-7", data);

    assert.deepEqual(result, { ok: true, message: "Sent. TastyLife will check it." });
    assert.equal(apiCalls[0].path, "/fleet/drivers/d-7/documents");
    const sent = apiCalls[0].body as FormData;
    assert.ok(sent instanceof FormData);
    assert.equal(sent.get("type"), "licence");
    assert.equal(sent.get("expires_on"), null);
    assert.equal(apiCalls[0].headers["content-type"], undefined);
  });

  it("adds a driver by phone, with the duplicate-protection key", async () => {
    apiAnswers(() => ({ status: 201, body: { data: { name: "Jean Mbala" } } }));

    const result = await actions.addDriver("+243810000001", "key-1");

    assert.deepEqual(result, { ok: true, message: "Jean Mbala is in your company." });
    assert.equal(apiCalls[0].method, "POST");
    assert.equal(apiCalls[0].path, "/fleet/drivers");
    assert.deepEqual(apiCalls[0].body, { phone: "+243810000001" });
    assert.equal(apiCalls[0].headers["idempotency-key"], "key-1");
    assert.equal(apiCalls[0].headers.authorization, "Bearer tok-fleet");
    assert.deepEqual(revalidated, ["/drivers"]);
  });

  it("shows the API's reason when a driver cannot be added", async () => {
    apiAnswers(() => apiError(422, "VALIDATION_FAILED", "Invalid.", { phone: ["No driver signed up with this number."] }));
    const result = await actions.addDriver("+243899999999", "key-2");
    assert.deepEqual(result, { ok: false, message: "No driver signed up with this number." });
    assert.deepEqual(revalidated, []);
  });

  it("pauses, resumes and lets go of a driver, refreshing the drivers page and the map", async () => {
    assert.equal((await actions.pauseDriver("d-1", "No helmet")).ok, true);
    assert.equal((await actions.resumeDriver("d-1")).ok, true);
    assert.equal((await actions.releaseDriver("d/1", "Left")).ok, true);

    assert.deepEqual(
      apiCalls.map((c) => `${c.method} ${c.path}`),
      ["POST /fleet/drivers/d-1/pause", "POST /fleet/drivers/d-1/resume", "POST /fleet/drivers/d%2F1/release"],
    );
    assert.deepEqual(apiCalls[0].body, { reason: "No helmet" });
    assert.deepEqual(revalidated, ["/drivers", "/", "/drivers", "/", "/drivers", "/"]);
  });

  it("records cash handed in, in minor units, and says what the fleet now holds", async () => {
    apiAnswers(() => ({ body: { data: { fleet_holds_minor: 5_000_000, currency: "CDF" } } }));

    const result = await actions.recordHandIn("d-1", 2_000_000, "CDF", "", "key-3");

    assert.equal(result.ok, true);
    assert.match(result.message ?? "", /^Recorded\. Your company now holds 50[\s\u202f\u00a0]000 FC\.$/);
    assert.deepEqual(apiCalls[0].body, { amount_minor: 2_000_000, currency: "CDF", note: null });
    assert.equal(apiCalls[0].headers["idempotency-key"], "key-3");
    assert.deepEqual(revalidated, ["/drivers", "/money"]);
  });
});

describe("shifts", () => {
  it("books a shift and refreshes the board", async () => {
    const result = await actions.bookShift("d-1", "2026-12-16T18:00:00+01:00", "2026-12-16T22:00:00+01:00", "key-4");

    assert.deepEqual(result, { ok: true, message: "Shift booked." });
    assert.deepEqual(apiCalls[0].body, { driver_id: "d-1", starts_at: "2026-12-16T18:00:00+01:00", ends_at: "2026-12-16T22:00:00+01:00" });
    assert.equal(apiCalls[0].headers["idempotency-key"], "key-4");
    assert.deepEqual(revalidated, ["/shifts"]);
  });

  it("shows why an overlapping shift was refused, with the field it is about", async () => {
    apiAnswers(() => apiError(422, "VALIDATION_FAILED", "Invalid.", { starts_at: ["This driver already has a shift then."] }));

    const result = await actions.bookShift("d-1", "a", "b", "key-5");

    assert.equal(result.ok, false);
    assert.equal(result.message, "This driver already has a shift then.");
    assert.deepEqual(result.fields, { starts_at: ["This driver already has a shift then."] });
    assert.deepEqual(revalidated, []);
  });

  it("cancels a shift and saves the drivers needed per hour", async () => {
    await actions.cancelShift("s-1");
    const targets = { "3": Array.from({ length: 24 }, (_, h) => (h === 19 ? 3 : 0)) };
    await actions.saveTargets(targets);

    assert.equal(`${apiCalls[0].method} ${apiCalls[0].path}`, "DELETE /fleet/shifts/s-1");
    assert.equal(`${apiCalls[1].method} ${apiCalls[1].path}`, "PUT /fleet/shift-targets");
    assert.deepEqual(apiCalls[1].body, { targets });
  });
});

describe("live map", () => {
  it("hands a delivery back to dispatch with the reason", async () => {
    const result = await actions.releaseDelivery("del-1", "Flat tyre", "key-6");
    assert.deepEqual(result, { ok: true, message: "Handed back. Dispatch is finding another driver." });
    assert.deepEqual(apiCalls[0].body, { reason: "Flat tyre" });
  });

  it("a picture that cannot be read is null, not an error on the screen", async () => {
    apiAnswers(() => apiError(500, "SERVER_ERROR", "Boom"));
    assert.equal(await actions.refreshLive(), null);
    assert.equal(await actions.deliveryDetail("del-1"), null);
  });

  it("messages every driver when none are chosen, and says how many got it", async () => {
    apiAnswers(() => ({ body: { data: { sent_to: 7 } } }));
    const result = await actions.messageDrivers("Rain in Gombe", [], "key-7");
    assert.deepEqual(result, { ok: true, message: "Sent to 7 drivers." });
    assert.deepEqual(apiCalls[0].body, { text: "Rain in Gombe", driver_ids: null });
  });
});

describe("team", () => {
  it("invites a dispatcher, and says when the email could not be sent", async () => {
    apiAnswers(() => ({ status: 201, body: { data: { invitation_sent: true } } }));
    assert.equal((await actions.addMember("Sarah", "sarah@kin.cd", "dispatcher")).message, "Invitation sent to sarah@kin.cd.");

    apiAnswers(() => ({ status: 201, body: { data: { invitation_sent: false } } }));
    assert.match((await actions.addMember("Paul", "paul@kin.cd", "dispatcher")).message ?? "", /could not be sent/);
    assert.deepEqual(apiCalls[0].body, { name: "Sarah", email: "sarah@kin.cd", role: "dispatcher" });
  });

  it("removes a member", async () => {
    await actions.removeMember(12);
    assert.equal(`${apiCalls[0].method} ${apiCalls[0].path}`, "DELETE /fleet/members/12");
  });
});

describe("the API being out of reach", () => {
  it("says so in the reader's language instead of failing", async () => {
    const recording = globalThis.fetch;
    globalThis.fetch = (async () => {
      throw new TypeError("network down");
    }) as typeof fetch;
    try {
      const result = await actions.pauseDriver("d-1", "x");
      assert.equal(result.ok, false);
      assert.equal(result.message, "Could not reach TastyLife. Try again in a moment.");
    } finally {
      globalThis.fetch = recording;
    }
  });
});

describe("language", () => {
  it("keeps a chosen language, and ignores one the portal does not have", async () => {
    await actions.switchLanguage("ln");
    assert.equal(cookieJar.get("tastylife_fleet_locale")?.value, "ln");
    await actions.switchLanguage("de");
    assert.equal(cookieJar.get("tastylife_fleet_locale")?.value, "ln");
  });
});
