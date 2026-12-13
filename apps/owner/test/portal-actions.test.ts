import assert from "node:assert/strict";
import { before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, resetNext, revalidated } from "./support/next.ts";

/**
 * The advanced pages' writes and downloads, as requests to the API (no
 * browser needed): retry-safe keys, the session token kept on the server.
 */
let actions: typeof import("../src/lib/portal-actions.ts");
let offerForm: typeof import("../src/lib/offer-form.ts");
let download: typeof import("../src/app/downloads/[kind]/route.ts");

before(async () => {
  actions = await import("../src/lib/portal-actions.ts");
  offerForm = await import("../src/lib/offer-form.ts");
  download = await import("../src/app/downloads/[kind]/route.ts");
});

const BRANCH = "22222222-2222-2222-2222-222222222222";
const OFFER = "77777777-7777-7777-7777-777777777777";

beforeEach(() => {
  resetNext();
  cookieJar.set("tastylife_owner_session", { value: "tok-1" });
  cookieJar.set("tastylife_lang", { value: "fr" });
});

describe("offer writes", () => {
  it("creates an offer with a retry-safe key and refreshes the page", async () => {
    const draft = offerForm.draftFrom({ ...offerForm.EMPTY_FIELDS, name: "Lunch", percent: "15" });
    const result = await actions.saveOffer(BRANCH, draft, null, "key-1");
    assert.equal(result.ok, true);
    const call = apiCalls.at(-1)!;
    assert.equal(call.method, "POST");
    assert.equal(call.path, `/owner/branches/${BRANCH}/offers`);
    assert.equal(call.headers["idempotency-key"], "key-1");
    assert.deepEqual(revalidated, ["/offers"]);
  });

  it("changes, pauses and refuses ids that are not ids", async () => {
    await actions.saveOffer(BRANCH, offerForm.draftFrom({ ...offerForm.EMPTY_FIELDS, name: "Lunch", percent: "20" }), OFFER);
    assert.equal(apiCalls.at(-1)!.method, "PATCH");
    await actions.setOfferState(BRANCH, OFFER, "paused", "key-2");
    assert.deepEqual(apiCalls.at(-1)!.body, { state: "paused" });
    assert.equal(apiCalls.at(-1)!.headers["idempotency-key"], "key-2");

    const before = apiCalls.length;
    assert.equal((await actions.setOfferState("../x", OFFER, "paused")).ok, false);
    assert.equal(apiCalls.length, before);
  });
});

describe("spreadsheet downloads", () => {
  it("passes the report through with the person's session and language, keeping only real dates", async () => {
    apiAnswers(() => ({ body: "x" }));
    const { NextRequest } = await import("next/server");
    const ok = await download.GET(new NextRequest(`http://portal/downloads/report?branch=${BRANCH}&from=2026-12-01&to=bad`), {
      params: Promise.resolve({ kind: "report" }),
    });
    assert.equal(ok.status, 200);
    const call = apiCalls.at(-1)!;
    assert.equal(call.path, `/owner/branches/${BRANCH}/reports/export?from=2026-12-01`);
    assert.equal(call.headers.authorization, "Bearer tok-1");
    assert.equal(call.headers["accept-language"], "fr");
  });

  it("sends a refused date range back to the reports page, which says why (S10)", async () => {
    apiAnswers(() => apiError(422, "VALIDATION_FAILED", "Check.", { to: ["The end date must be on or after the start date."] }));
    const { NextRequest } = await import("next/server");
    const back = await download.GET(new NextRequest(`http://portal/downloads/report?branch=${BRANCH}&from=2026-12-07&to=2026-12-01`), {
      params: Promise.resolve({ kind: "report" }),
    });
    assert.equal(back.status, 303);
    assert.equal(back.headers.get("location"), "http://portal/reports?from=2026-12-07&to=2026-12-01");
  });

  it("refuses the menu for all branches, unknown kinds and no session", async () => {
    const { NextRequest } = await import("next/server");
    const odd = await download.GET(new NextRequest("http://portal/downloads/menu?branch=all"), { params: Promise.resolve({ kind: "menu" }) });
    assert.equal(odd.status, 404);
    const other = await download.GET(new NextRequest(`http://portal/downloads/secrets?branch=${BRANCH}`), { params: Promise.resolve({ kind: "secrets" }) });
    assert.equal(other.status, 404);
    cookieJar.clear();
    const anonymous = await download.GET(new NextRequest(`http://portal/downloads/menu?branch=${BRANCH}`), { params: Promise.resolve({ kind: "menu" }) });
    assert.equal(anonymous.status, 404);
    assert.equal(apiCalls.length, 0);
  });
});
