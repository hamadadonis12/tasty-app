import assert from "node:assert/strict";
import { before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, redirectOf, resetNext, revalidated } from "./support/next.ts";

/**
 * The admin console's server actions (tracker AP-21): what each sends to the
 * API, what it refreshes, and what it tells the administrator when the API
 * refuses. These are decisions about real drivers, restaurants and accounts;
 * a silent failure would leave the page looking as if they went through.
 */
let session: typeof import("../src/lib/session.ts");
let actions: typeof import("../src/lib/actions.ts");

before(async () => {
  session = await import("../src/lib/session.ts");
  actions = await import("../src/lib/actions.ts");
});

const SESSION = "tastylife_admin_session";
const CHALLENGE = "tastylife_admin_2fa";
const BROWSER = "tastylife_admin_browser";

function form(fields: Record<string, string>): FormData {
  const data = new FormData();
  for (const [key, value] of Object.entries(fields)) data.set(key, value);
  return data;
}

const last = () => apiCalls[apiCalls.length - 1];

beforeEach(() => {
  resetNext();
  // English sentences, so the assertions read naturally.
  cookieJar.set("tastylife_lang", { value: "en" });
});

describe("signing in (AP-04, two-step)", () => {
  it("keeps the token in a short-lived httpOnly cookie", async () => {
    apiAnswers(() => ({ body: { data: { token: "tok-1", user: { name: "Ops" } } } }));

    const to = await redirectOf(() => session.signIn({ error: null }, form({ identifier: "ops@tastylife.cd", password: "pw" })));

    assert.equal(to, "/");
    assert.match((last().body as { device_name: string }).device_name, /^admin-console:[0-9a-f-]{36}$/);
    // This browser's own id, kept for the sign-in page only (NF-150).
    const device = (last().body as { device: { install_id: string; platform: string } }).device;
    assert.deepEqual(device, { install_id: cookieJar.get(BROWSER)?.value, platform: "web" });
    assert.match(device.install_id, /^[0-9a-f-]{36}$/);
    assert.equal(cookieJar.get(BROWSER)?.options?.httpOnly, true);
    assert.equal(cookieJar.get(BROWSER)?.options?.path, "/login");
    assert.equal(cookieJar.get(SESSION)?.value, "tok-1");
    assert.equal(cookieJar.get(SESSION)?.options?.httpOnly, true);
    // Four hours: this console can suspend restaurants.
    assert.equal(cookieJar.get(SESSION)?.options?.maxAge, 4 * 60 * 60);
  });

  it("asks for the code when two-step sign-in is on", async () => {
    apiAnswers(() => ({ body: { data: { two_factor_required: true, challenge: "ch-1" } } }));

    const state = await session.signIn({ error: null }, form({ identifier: "ops@tastylife.cd", password: "pw" }));

    assert.deepEqual(state, { error: null, needsCode: true });
    assert.equal(cookieJar.get(CHALLENGE)?.value, "ch-1");
    assert.equal(cookieJar.has(SESSION), false);
  });

  it("the code is exchanged for a session; a wrong one says so", async () => {
    cookieJar.set(CHALLENGE, { value: "ch-1" });
    apiAnswers(() => apiError(422, "VALIDATION_FAILED", "Invalid.", { code: ["That code is not correct."] }));

    assert.deepEqual(await session.answerTwoFactor({ error: null, needsCode: true }, form({ code: "000000" })), {
      error: "That code is not correct.",
      needsCode: true,
    });

    apiAnswers(() => ({ body: { data: { token: "tok-2" } } }));
    assert.equal(await redirectOf(() => session.answerTwoFactor({ error: null, needsCode: true }, form({ code: "123456" }))), "/");
    assert.deepEqual(last().body, { challenge: "ch-1", code: "123456", device: { install_id: cookieJar.get(BROWSER)?.value, platform: "web" } });
    assert.equal(cookieJar.get(SESSION)?.value, "tok-2");
    assert.equal(cookieJar.has(CHALLENGE), false);
  });

  it("an expired challenge starts again from the password", async () => {
    cookieJar.set(CHALLENGE, { value: "ch-1" });
    apiAnswers(() => apiError(401, "UNAUTHENTICATED", "This sign-in has expired."));

    assert.equal(await redirectOf(() => session.answerTwoFactor({ error: null, needsCode: true }, form({ code: "123456" }))), "/login?expired=1");
  });
});

describe("driver verification (AP-02)", () => {
  it("a refusal needs a reason, asked for before calling the API", async () => {
    const result = await actions.decideKyc(null, form({ driver: "d-1", decision: "rejected", reason: " " }));

    assert.equal(result.ok, false);
    assert.equal(apiCalls.length, 0);
  });

  it("sends the decision with a duplicate-protection key and refreshes the driver", async () => {
    const result = await actions.decideKyc(null, form({ driver: "d-1", decision: "approved" }));

    assert.equal(result.ok, true);
    assert.equal(`${last().method} ${last().path}`, "POST /admin/drivers/d-1/kyc");
    assert.deepEqual(last().body, { decision: "approved", reason: null });
    assert.match(last().headers["idempotency-key"], /^[0-9a-f]{64}$/);
    assert.deepEqual(revalidated, ["/drivers", "/drivers/d-1"]);
  });

  it("the same decision twice sends the same key, so the API acts once (AP-07)", async () => {
    await actions.decideKyc(null, form({ driver: "d-1", decision: "suspended", reason: "Expired licence" }));
    await actions.decideKyc(null, form({ driver: "d-1", decision: "suspended", reason: "Expired licence" }));
    await actions.decideKyc(null, form({ driver: "d-1", decision: "suspended", reason: "Another reason" }));

    assert.equal(apiCalls[0].headers["idempotency-key"], apiCalls[1].headers["idempotency-key"]);
    assert.notEqual(apiCalls[1].headers["idempotency-key"], apiCalls[2].headers["idempotency-key"]);
  });

  it("passes on the API's hint and request id when it refuses (NF-147)", async () => {
    apiAnswers(() => ({
      status: 409,
      body: {
        error: {
          code: "INVALID_KYC_TRANSITION",
          message: "That decision is not possible now.",
          details: { hint: "Reload the driver first." },
          request_id: "req-42",
        },
      },
    }));

    const result = await actions.decideKyc(null, form({ driver: "d-1", decision: "approved" }));

    assert.equal(result.ok, false);
    assert.match(result.message, /That decision is not possible now\./);
    assert.match(result.message, /Reload the driver first\./);
    assert.match(result.message, /req-42/);
  });
});

describe("promotions, in Kinshasa time (AP-15, G-164)", () => {
  it("creates a promotion with the typed times read as Kinshasa time", async () => {
    const result = await actions.createPromotion(
      null,
      form({ restaurant_id: "r-1", placement: "home_top", priority: "50", starts_at: "2026-12-24T10:00", ends_at: "2026-12-26T22:00" }),
    );

    assert.equal(result.ok, true);
    assert.deepEqual(last().body, {
      restaurant_id: "r-1",
      placement: "home_top",
      priority: 50,
      starts_at: "2026-12-24T09:00:00.000Z",
      ends_at: "2026-12-26T21:00:00.000Z",
    });
  });

  it("refuses a date that is not one, without calling the API (NF-146)", async () => {
    const result = await actions.createPromotion(
      null,
      form({ restaurant_id: "r-1", placement: "home_top", starts_at: "tomorrow" }),
    );

    assert.equal(result.ok, false);
    assert.equal(apiCalls.length, 0);
  });

  it("editing only the priority leaves the times alone (G-164)", async () => {
    // Started at 10:00:45 Kinshasa time; the box shows 10:00.
    await actions.updatePromotion(
      null,
      form({
        promotion: "p-1",
        priority: "80",
        starts_at: "2026-12-24T10:00",
        ends_at: "",
        original_starts_at: "2026-12-24T09:00:45Z",
        original_ends_at: "",
      }),
    );

    assert.equal(`${last().method} ${last().path}`, "PATCH /admin/promotions/p-1");
    assert.deepEqual(last().body, { priority: 80 });
  });

  it("a changed start is sent in Kinshasa time, and a cleared end removes it", async () => {
    await actions.updatePromotion(
      null,
      form({
        promotion: "p-1",
        priority: "50",
        starts_at: "2026-12-24T12:30",
        ends_at: "",
        original_starts_at: "2026-12-24T09:00:00Z",
        original_ends_at: "2026-12-26T21:00:00Z",
      }),
    );

    assert.deepEqual(last().body, { priority: 50, starts_at: "2026-12-24T11:30:00.000Z", ends_at: null });
  });
});

describe("dispatch and accounts", () => {
  it("zero offers is reported as nobody found, not as dispatched", async () => {
    apiAnswers(() => ({ body: { data: { offers: 0 } } }));

    const result = await actions.dispatchOrder(null, form({ order: "o-1", reference: "TL-1" }));

    assert.equal(result.ok, false);
    assert.match(result.message, /TL-1/);
    assert.deepEqual(revalidated, [], "the message must stay on screen");
  });

  it("an offer sent refreshes the board", async () => {
    apiAnswers(() => ({ body: { data: { offers: 3 } } }));

    const result = await actions.dispatchOrder(null, form({ order: "o-1", reference: "TL-1" }));

    assert.deepEqual(result, { ok: true, message: "TL-1 offered to 3 drivers." });
    assert.deepEqual(revalidated, ["/deliveries", "/"]);
  });

  it("an account action needs a real account id and a reason", async () => {
    assert.equal((await actions.accountAction(null, form({ user: "not-an-id", action: "suspend", reason: "Fraud" }))).ok, false);
    assert.equal(
      (await actions.accountAction(null, form({ user: "11111111-1111-1111-1111-111111111111", action: "suspend", reason: "x" }))).ok,
      false,
    );
    assert.equal(apiCalls.length, 0);

    await actions.accountAction(null, form({ user: "11111111-1111-1111-1111-111111111111", action: "reset2fa", reason: "Lost phone" }));
    assert.equal(last().path, "/admin/accounts/11111111-1111-1111-1111-111111111111/two-factor/reset");
    assert.deepEqual(last().body, { reason: "Lost phone" });
  });

  it("a restaurant suspension needs a reason", async () => {
    const refused = await actions.changeRestaurantStatus(null, form({ restaurant: "r-1", status: "suspended" }));
    assert.equal(refused.ok, false);
    assert.equal(apiCalls.length, 0);

    await actions.changeRestaurantStatus(null, form({ restaurant: "r-1", status: "suspended", reason: "Hygiene inspection" }));
    assert.deepEqual(last().body, { status: "suspended", reason: "Hygiene inspection" });
  });
});
