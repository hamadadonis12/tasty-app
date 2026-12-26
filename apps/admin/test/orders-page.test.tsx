/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, cookieJar, resetNext, type ApiCall } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/** The orders list of the portal redesign (Dec 2026): views with counts, filters, and one row per order. */
type Page = (props: { searchParams: Promise<Record<string, string>> }) => Promise<React.ReactElement>;
let OrdersPage: Page;

before(async () => {
  OrdersPage = (await import("../src/app/(console)/orders/page.tsx")).default as unknown as Page;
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

const ZONE = "55555555-5555-4555-8555-555555555555";
const row = (over: Record<string, unknown>) => ({
  id: "o-1", reference: "TL-8812", status: "picked_up", status_label: "On the way", restaurant: "Pizza Kin", branch: "Gombe",
  customer_name: "Marie Kabila", item_count: 2, total_centimes: 3525000, currency: "CDF", placed_at: "2026-12-26T18:12:00Z",
  zone: "Gombe", stage: "toCustomer", progress: 82, driver: { name: "Jean M.", company: "Kin Express" }, flag: { kind: "late", minutes: 24 }, ...over,
});

function answers(call: ApiCall) {
  const path = call.path.split("?")[0];
  if (path === "/auth/me") return { body: { data: { user: { name: "Grace", role: "tastylife_admin", permissions: ["admin.order.view", "admin.data.export"] } } } };
  if (path === "/admin/orders/views")
    return { body: { data: { counts: { all: 1846, live: 214, late: 12, no_driver: 3, cancelled: 21, refunds: 4 }, zones: [{ id: ZONE, name: "Gombe" }], restaurants: [] } } };
  if (path === "/admin/orders")
    return {
      body: {
        data: [row({}), row({ id: "o-2", reference: "TL-8810", status: "ready", status_label: "Ready", driver: null, stage: "offerPending", flag: { kind: "no_driver", minutes: 9 } })],
        meta: { page: 1, per_page: 25, total: 1846 },
      },
    };
  return { body: { data: null } };
}

describe("the orders list", () => {
  it("shows the views with their counts, the driver and company, and what is wrong", async () => {
    apiAnswers(answers);
    view = await render(await OrdersPage({ searchParams: Promise.resolve({}) }));
    const text = view.text();
    assert.match(text, /All1 846/);
    assert.match(text, /Late12/);
    assert.ok(view.get('a[href="/orders?view=no_driver"]'));
    assert.match(text, /Jean M\./);
    assert.match(text, /Kin Express/);
    assert.match(text, /Late 24 min/);
    assert.match(text, /Looking for a driver/);
    assert.match(text, /No driver 9 min/);
    assert.ok(view.get('a[href="/orders/o-1"]'));
    assert.match(text, /Showing 2 of 1 846/);
  });

  it("passes a view, a zone and a day to the API, and keeps them in each link", async () => {
    apiAnswers(answers);
    view = await render(await OrdersPage({ searchParams: Promise.resolve({ view: "late", zone: ZONE, day: "today", payment: "bitcoin" }) }));
    const call = apiCalls.find((c) => c.path.startsWith("/admin/orders?"))!;
    assert.match(call.path, /view=late/);
    assert.match(call.path, new RegExp(`zone=${ZONE}`));
    assert.match(call.path, /from=\d{4}-\d{2}-\d{2}&to=\d{4}-\d{2}-\d{2}/);
    assert.doesNotMatch(call.path, /payment=/, "an unknown payment is ignored");
    // The counts are for every view, with the other filters.
    assert.doesNotMatch(apiCalls.find((c) => c.path.startsWith("/admin/orders/views"))!.path, /view=/);
    assert.match(view.text(), /Zone: Gombe/);
    assert.ok(view.get(`a[href="/orders?view=cancelled&zone=${ZONE}&day=today"]`));
  });
});
