/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, cookieJar, resetNext } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/** Growth and offers, as the portal redesign draws it (Dec 2026). */
type Page = (props: { searchParams: Promise<Record<string, string>> }) => Promise<React.ReactElement>;
let GrowthSummaryPage: Page;
before(async () => {
  GrowthSummaryPage = (await import("../src/app/(console)/growth/summary/page.tsx")).default as unknown as Page;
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

const board = {
  currency: "CDF",
  today: { promo_share_percent: 38, promo_cost_minor: 112000000, promo_cost_share_percent: 13, new_customers: 286, came_back_percent: 61, came_back_of: 4200 },
  lines: { promo_share: [30, 32, 35, 33, 36, 37, 38], promo_cost: [1, 2, 3, 4, 5, 6, 7], new_customers: [200, 210, 230, 250, 260, 270, 286] },
  codes_view: "live",
  code_counts: { live: 3, scheduled: 1, ended: 24 },
  codes: [
    { id: "c-1", code: "NOEL25", kind: "percent", percent: 25, amount_minor: null, max_discount_minor: 500000, min_subtotal_minor: null, first_order_only: false, restaurant: null, starts_at: null, ends_at: "2026-12-26T22:00:00Z", funded_by: "platform", restaurant_share_percent: null, uses: 1284, sales_minor: 320000000 },
    { id: "c-2", code: "FREEDEL", kind: "fixed", percent: null, amount_minor: 200000, max_discount_minor: null, min_subtotal_minor: 2000000, first_order_only: false, restaurant: null, starts_at: null, ends_at: null, funded_by: "shared", restaurant_share_percent: 50, uses: 842, sales_minor: 190000000 },
  ],
  offers_to_approve: 3,
  banners: [{ id: "b-1", title: "Christmas feast, 25% off", code: "NOEL25", live: true, ends_at: "2026-12-26T22:00:00Z", position: 1 }],
  messages: [{ id: "m-1", name: "Christmas dinner push", sent_at: "2026-12-26T17:00:00Z", recurring: false, people: 41200, opened_percent: 12.4, ordered_percent: 4.1 }],
};

describe("growth and offers", () => {
  it("shows today's figures, the codes, banners and messages", async () => {
    apiAnswers((call) => (call.path.startsWith("/auth/me") ? { body: { data: { user: { name: "Grace", role: "tastylife_admin", permissions: [] } } } } : { body: { data: board } }));
    view = await render(await GrowthSummaryPage({ searchParams: Promise.resolve({ codes: "scheduled" }) }));
    const text = view.text();

    assert.equal(apiCalls.find((c) => c.path.startsWith("/admin/growth"))!.path, "/admin/growth/board?codes=scheduled");
    assert.match(text, /Offers to approve 3/);
    assert.match(text, /38%/);
    assert.match(text, /1\.12 M FC/);
    assert.match(text, /13% of sales/);
    assert.match(text, /of last month's 4,200 new/);
    assert.match(text, /25% off, max 5 000 FC/);
    assert.match(text, /20 000 FC off|2 000 FC off, over 20 000 FC/);
    assert.match(text, /Shared 50\/50/);
    assert.match(text, /Ended 24/);
    assert.match(text, /Home banner 1, live/);
    assert.match(text, /4\.1% ordered/);
    assert.match(text, /12\.4% opened/);
  });
});
