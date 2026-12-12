/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, cookieJar, resetNext, revalidated } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/**
 * Restaurant papers, contracts and payout accounts in the console (close-out A5).
 */
let QueuePage: typeof import("../src/app/(console)/restaurant-kyc/page.tsx").default;
let RestaurantPage: typeof import("../src/app/(console)/restaurant-kyc/[restaurant]/page.tsx").default;
let ContractsPage: typeof import("../src/app/(console)/restaurant-kyc/contracts/page.tsx").default;
let actions: typeof import("../src/app/(console)/restaurant-kyc/actions.ts");

before(async () => {
  QueuePage = (await import("../src/app/(console)/restaurant-kyc/page.tsx")).default;
  RestaurantPage = (await import("../src/app/(console)/restaurant-kyc/[restaurant]/page.tsx")).default;
  ContractsPage = (await import("../src/app/(console)/restaurant-kyc/contracts/page.tsx")).default;
  actions = await import("../src/app/(console)/restaurant-kyc/actions.ts");
});

let view: Rendered | null = null;

beforeEach(() => {
  resetNext();
  cookieJar.set("tastylife_admin_session", { value: "tok-1" });
  cookieJar.set("tastylife_lang", { value: "en" });
});

afterEach(async () => {
  await view?.unmount();
  view = null;
});

const DOC = "55555555-5555-4555-8555-555555555555";
const RESTAURANT = "66666666-6666-4666-8666-666666666666";
const CONTRACT = "77777777-7777-4777-8777-777777777777";

const form = (fields: Record<string, string>): FormData => {
  const data = new FormData();
  for (const [k, v] of Object.entries(fields)) data.set(k, v);
  return data;
};

const doc = (over: Record<string, unknown> = {}) => ({
  id: DOC, type: "owner_id", status: "pending", reference: null, expires_on: "2029-05-01", uploaded_at: "2026-12-10T08:00:00+00:00",
  reviewed_at: null, review_note: null, file_available: true, restaurant: { id: RESTAURANT, name: "Chez Maman" }, ...over,
});

describe("the review queue", () => {
  it("lists papers waiting, with the file and approve or refuse, and an expiry date for an ID", async () => {
    apiAnswers(() => ({ body: { data: [doc()], meta: {} } }));

    view = await render(await QueuePage({ searchParams: Promise.resolve({}) }));

    assert.equal(apiCalls[0].path, "/admin/restaurant-kyc/documents?status=pending");
    assert.match(view.text(), /Chez Maman/);
    assert.match(view.text(), /Owner's identity document/);
    assert.ok(view.get(`a[href="/restaurant-kyc/file/${DOC}"]`));
    assert.ok(view.get('input[name="expires_on"]'));
    assert.match(view.text(), /Approve/);
    assert.match(view.text(), /Refuse/);
    assert.doesNotMatch(view.text(), /undefined|NaN/);
  });

  it("refuses a paper only with a reason, and approves with the date", async () => {
    assert.equal((await actions.rejectDocument(null, form({ document: DOC, reason: "" }))).ok, false);
    assert.equal(apiCalls.length, 0);

    await actions.rejectDocument(null, form({ document: DOC, reason: "Blurred" }));
    assert.equal(apiCalls[0].path, `/admin/restaurant-kyc/documents/${DOC}/review`);
    assert.deepEqual(apiCalls[0].body, { decision: "rejected", reason: "Blurred" });

    await actions.approveDocument(null, form({ document: DOC, expires_on: "2029-05-01" }));
    assert.deepEqual(apiCalls[1].body, { decision: "approved", expires_on: "2029-05-01" });
    assert.ok(revalidated.includes("/restaurant-kyc"));
  });
});

describe("one restaurant", () => {
  it("says what is missing before it may go live", async () => {
    apiAnswers(() => ({ body: { data: {
      restaurant: { id: RESTAURANT, name: "Chez Maman" }, ready: false, missing: ["contract", "payout_account"],
      documents: [{ type: "rccm", required: true, state: "approved", approved: doc({ type: "rccm", status: "approved", expires_on: null }), pending: null, rejected: null }],
      contract: { in_force: null, must_accept: true, accepted_at: null, last_accepted_version: null },
      payout_account: { verified: false, in_use: null, waiting: null },
      history: [doc({ type: "rccm", status: "approved" })], payout_history: [],
    } } }));

    view = await render(await RestaurantPage({ params: Promise.resolve({ restaurant: RESTAURANT }) }));

    assert.match(view.text(), /Not ready to go live/);
    assert.match(view.text(), /Contract in force not accepted/);
    assert.match(view.text(), /No verified payout account/);
    assert.match(view.text(), /No contract published yet/);
  });
});

describe("contracts", () => {
  it("lists versions and publishes a draft", async () => {
    apiAnswers(() => ({ body: { data: [
      { id: CONTRACT, version: "2027-01", title: "Contrat", commission_bps: 1250, payout_terms: "Lundi", language: "fr", restaurant_id: null, restaurant_name: null, status: "draft", published_at: null, created_at: null, acceptances: 0 },
    ], meta: {} } }));

    view = await render(await ContractsPage());
    assert.match(view.text(), /12\.50 %/);
    assert.match(view.text(), /Every restaurant/);
    assert.equal(view.container.querySelectorAll('input[name="contract"]').length, 1);
  });

  it("turns the percentage into basis points and checks the fields first", async () => {
    assert.equal((await actions.draftContract(null, form({ version: "v1", title: "C", body: "Texte", payout_terms: "Lundi", commission: "abc" }))).ok, false);
    assert.equal((await actions.draftContract(null, form({ version: "v1", title: "", body: "", payout_terms: "", commission: "15" }))).ok, false);
    assert.equal(apiCalls.length, 0);

    await actions.draftContract(null, form({ version: "v1", title: "C", body: "Texte", payout_terms: "Lundi", commission: "12,5", language: "fr" }));
    assert.equal(apiCalls[0].path, "/admin/restaurant-kyc/contracts");
    assert.deepEqual(apiCalls[0].body, { version: "v1", title: "C", body: "Texte", payout_terms: "Lundi", language: "fr", commission_bps: 1250 });

    await actions.publishContract(null, form({ contract: CONTRACT }));
    assert.equal(apiCalls[1].path, `/admin/restaurant-kyc/contracts/${CONTRACT}/publish`);
  });
});
