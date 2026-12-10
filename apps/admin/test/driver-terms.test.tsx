/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, resetNext, revalidated } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/**
 * The driver agreement and payout accounts in the console (tracker G-121).
 */
let AgreementsPage: typeof import("../src/app/(console)/drivers/agreements/page.tsx").default;
let PayoutAccountsPage: typeof import("../src/app/(console)/drivers/payout-accounts/page.tsx").default;
let PayoutAccountPage: typeof import("../src/app/(console)/drivers/payout-accounts/[account]/page.tsx").default;
let actions: typeof import("../src/lib/driver-terms-actions.ts");

before(async () => {
  AgreementsPage = (await import("../src/app/(console)/drivers/agreements/page.tsx")).default;
  PayoutAccountsPage = (await import("../src/app/(console)/drivers/payout-accounts/page.tsx")).default;
  PayoutAccountPage = (await import("../src/app/(console)/drivers/payout-accounts/[account]/page.tsx")).default;
  actions = await import("../src/lib/driver-terms-actions.ts");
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

const AGREEMENT = "33333333-3333-3333-3333-333333333333";
const ACCOUNT = "44444444-4444-4444-4444-444444444444";

const form = (fields: Record<string, string>): FormData => {
  const data = new FormData();
  for (const [k, v] of Object.entries(fields)) data.set(k, v);
  return data;
};

const account = (over: Record<string, unknown> = {}) => ({
  id: ACCOUNT,
  method: "mobile_money",
  network: "mpesa",
  label: "M-Pesa ••• 4521",
  status: "pending",
  state: "pending",
  submitted_at: "2026-12-10T08:00:00+00:00",
  verified_at: null,
  usable_from: "2026-12-11T08:00:00+00:00",
  rejected_at: null,
  rejection_reason: null,
  driver: { id: "d-1", name: "Jean Mukendi" },
  ...over,
});

describe("driver terms (G-121)", () => {
  it("lists the versions, the one in force and how many drivers accepted it", async () => {
    apiAnswers(() => ({ body: { data: [
      { id: AGREEMENT, version: "v2", title: "Conditions", body: "Texte v2", language: "fr", status: "draft", published_at: null, created_at: null, accepted_count: 0 },
      { id: "a-1", version: "v1", title: "Conditions", body: "Texte v1", language: "fr", status: "in_force", published_at: "2026-12-01T09:00:00+00:00", created_at: null, accepted_count: 12 },
    ], meta: { version_in_force: "v1", drivers: 30 } } }));

    view = await render(await AgreementsPage());

    assert.match(view.text(), /Version v1 is in force/);
    assert.match(view.text(), /accepted by 12 of 30 drivers/);
    assert.match(view.text(), /Draft/);
    // Only the draft can be published.
    assert.equal(view.container.querySelectorAll('input[name="agreement"]').length, 1);
    assert.doesNotMatch(view.text(), /undefined|NaN/);
  });

  it("saves a draft only with a name, a title and a text, and publishes with a duplicate-protection key", async () => {
    const empty = await actions.draftAgreement(null, form({ version: "v3", title: "", body: "" }));
    assert.equal(empty.ok, false);
    assert.equal(apiCalls.length, 0);

    await actions.draftAgreement(null, form({ version: "v3", title: "Conditions", body: "Le livreur accepte…", language: "fr" }));
    assert.equal(apiCalls[0].path, "/admin/drivers/agreements");
    assert.deepEqual(apiCalls[0].body, { version: "v3", title: "Conditions", body: "Le livreur accepte…", language: "fr" });

    const published = await actions.publishAgreement(null, form({ agreement: AGREEMENT }));
    assert.equal(published.ok, true);
    assert.equal(apiCalls[1].path, `/admin/drivers/agreements/${AGREEMENT}/publish`);
    assert.ok(apiCalls[1].headers["Idempotency-Key"] ?? apiCalls[1].headers["idempotency-key"]);
    assert.ok(revalidated.includes("/drivers/agreements"));
  });
});

describe("payout accounts (G-121)", () => {
  it("lists changes waiting for a check, masked", async () => {
    apiAnswers(() => ({ body: { data: [account()], meta: {} } }));

    view = await render(await PayoutAccountsPage({ searchParams: Promise.resolve({}) }));

    assert.equal(apiCalls[0].path, "/admin/drivers/payout-accounts?status=pending");
    assert.match(view.text(), /M-Pesa ••• 4521/);
    assert.match(view.text(), /Jean Mukendi/);
    assert.ok(view.get(`a[href="/drivers/payout-accounts/${ACCOUNT}"]`));
  });

  it("shows the full details to check, with verify and refuse", async () => {
    apiAnswers(() => ({ body: { data: account({ details: { phone: "+243810004521", holder_name: "Jean Mukendi" } }) } }));

    view = await render(await PayoutAccountPage({ params: Promise.resolve({ account: ACCOUNT }) }));

    assert.match(view.text(), /\+243810004521/);
    assert.match(view.text(), /recorded in the audit log/);
    assert.match(view.text(), /Verify/);
    assert.match(view.text(), /Refuse/);
  });

  it("says why when the API refuses to show the details", async () => {
    apiAnswers(() => apiError(403, "FORBIDDEN", "You do not have permission to do that."));

    view = await render(await PayoutAccountPage({ params: Promise.resolve({ account: ACCOUNT }) }));

    assert.match(view.text(), /permission/);
    assert.doesNotMatch(view.text(), /Verify/);
  });

  it("refuses an account only with a reason", async () => {
    const bare = await actions.rejectPayoutAccount(null, form({ account: ACCOUNT, reason: "" }));
    assert.equal(bare.ok, false);
    assert.equal(apiCalls.length, 0);

    await actions.rejectPayoutAccount(null, form({ account: ACCOUNT, reason: "Name does not match" }));
    assert.equal(apiCalls[0].path, `/admin/drivers/payout-accounts/${ACCOUNT}/reject`);
    assert.deepEqual(apiCalls[0].body, { reason: "Name does not match" });

    await actions.verifyPayoutAccount(null, form({ account: ACCOUNT }));
    assert.equal(apiCalls[1].path, `/admin/drivers/payout-accounts/${ACCOUNT}/verify`);
  });
});
