/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, cookieJar, resetNext } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/** One restaurant, as the portal redesign draws it (Dec 2026). */
type Page = (props: { params: Promise<{ restaurant: string }> }) => Promise<React.ReactElement>;
let RestaurantPage: Page;
before(async () => {
  RestaurantPage = (await import("../src/app/(console)/restaurants/[restaurant]/page.tsx")).default as unknown as Page;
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

const restaurant = {
  id: "r-1", name: "Pizza Kin", status: "active", status_reason: null, is_orderable: true, allowed_statuses: ["suspended", "closed"],
  branches: [{ id: "b-1", name: "Gombe", address: "Avenue du Commerce 14", is_open: true, h3_cell: null, auto_accept: null }],
  members: [], setup: null, has_commission: true,
};
const day = (orders: number) => ({ date: "2026-12-20", orders, sales_minor: orders * 1000000, cancelled: 0, ready_on_time_percent: 90 });
const overview = {
  now: "open", health: 97, rating: 4.6, cuisine: "Pizza", zones: ["Gombe", "Limete"], owner_phone_masked: "••••••••2210", currency: "CDF", since: "2025-05-12T10:00:00Z",
  week: {
    sales_minor: 890000000, sales_before_minor: 800000000, orders: 612, orders_before: 600, accept_seconds: 48,
    ready_on_time_percent: 93, ready_on_time_before_percent: 91, cancelled_percent: 0.8, cancelled_before_percent: 1.2,
    by_day: [1, 2, 3, 4, 5, 6, 7].map(day),
  },
  business: { rccm: "CD/KIN/RCCM/24-B-01882", nif: "A2401882Q", contract: { version: 3, accepted_at: "2025-05-12T10:00:00Z" }, commission: { percent: 15, fixed_minor: 0 }, payout_account: { label: "Equity BCDC ···· 4471", method: "bank" } },
  branches: [{ id: "b-1", name: "Gombe", address: "Avenue du Commerce 14", now: "busy", busy_minutes: 15, hours_today: "11:00–23:00", zone: "Gombe", orders_today: 142 }],
  menu: { dishes: 38, with_photos: 31, sold_out: [{ item: "Garlic bread", branch: "Gombe" }], last_change_at: "2026-12-26T15:20:00Z" },
  people: { owner: "Didier Kabasele", owner_email: "owner@pizzakin.cd", managers: [], staff: 3 },
  watch: [{ kind: "document_expiring", type: "health_permit", date: "2027-01-31" }],
  pos: { id: "c-1", status: "active", environment: "production", store_status: "open" },
};

describe("one restaurant's page", () => {
  it("shows the week, business details, branches, menu, people and what to watch", async () => {
    apiAnswers((call) => {
      if (call.path.startsWith("/auth/me")) return { body: { data: { user: { name: "Grace", role: "tastylife_admin", permissions: ["admin.restaurant.manage", "admin.contact.reveal"] } } } };
      if (call.path.endsWith("/overview")) return { body: { data: overview } };
      if (call.path.endsWith("/images")) return { status: 404, body: { error: { message: "no" } } };
      if (call.path.endsWith("/details/menu")) return { body: { data: { currency: "CDF", categories: [{ name: "Pizzas", items: [{ id: "i-1", name: "Margherita", price_minor: 1200000, photo: false, sold_out_at: ["Gombe"] }] }] } } };
      if (call.path.endsWith("/details/money")) return { body: { data: { statements: [{ id: "s-1", number: "ST-2026-51", from: "2026-12-15", to: "2026-12-21", sales_minor: 100000000, commission_minor: 15000000, adjustments_minor: 0, net_minor: 85000000, status: "issued", paid_at: null, currency: "CDF" }], next_statement: [] } } };
      if (call.path.endsWith("/details/reviews")) return { body: { data: { average: 4.6, count: 120, rows: [{ id: "r-1", stars: 5, comment: "Hot and fast", customer: "Ruth M.", branch: "Gombe", status: "published", reply: null, reported: false, at: "2026-12-20T18:00:00Z" }] } } };
      if (call.path.endsWith("/details/audit")) return { body: { data: { rows: [{ id: "a-1", action: "branch.created", actor: "Aline Tshibangu", reason: null, on_branch: true, at: "2026-12-20T18:00:00Z" }] } } };
      return { body: { data: restaurant } };
    });
    view = await render(await RestaurantPage({ params: Promise.resolve({ restaurant: "r-1" }) }));
    const text = view.text();

    assert.match(text, /Health 97/);
    assert.match(text, /Pizza · Gombe and Limete · on TastyLife since May 2025 · owner Didier Kabasele, ••••••••2210/);
    assert.match(text, /8\.9 M FC/);
    assert.match(text, /accepts in 48 s/);
    assert.match(text, /2 points better/);
    assert.match(text, /CD\/KIN\/RCCM\/24-B-01882/);
    assert.match(text, /Version 3, signed 12 May 2025/);
    assert.match(text, /15% per order/);
    assert.match(text, /Busy \+15 min/);
    assert.match(text, /142 orders today/);
    assert.match(text, /38, 31 with photos/);
    assert.match(text, /Garlic bread \(Gombe\)/);
    assert.match(text, /0\.4 points better/);
    assert.match(text, /3 people/);
    assert.match(text, /ends on 31 January/);
    assert.match(text, /Connected/);
    assert.match(text, /Pause restaurant/);
    assert.ok(view.get('a[href="/orders?restaurant=r-1"]'));
    assert.ok(view.get('a[href="/restaurant-kyc/r-1"]'));
    assert.ok(view.get('a[href="/integrations/c-1"]'));
    // The tabs the redesign adds: menu, money, reviews, audit log, and adding a branch.
    assert.match(text, /Margherita/);
    assert.match(text, /Sold out at Gombe/);
    assert.match(text, /ST-2026-51/);
    assert.match(text, /4\.6 ★ from 120 reviews/);
    assert.match(text, /Hot and fast/);
    assert.match(text, /Ruth M\./);
    assert.match(text, /Add branch/);
    assert.ok(view.get('input[name="lat"]'));
  });

  it("still shows the restaurant when the overview answers with something else", async () => {
    apiAnswers((call) => {
      if (call.path.startsWith("/auth/me")) return { body: { data: { user: { name: "Grace", role: "tastylife_admin", permissions: [] } } } };
      if (call.path.endsWith("/overview")) return { body: { data: { unexpected: true } } };
      if (call.path.endsWith("/images")) return { status: 404, body: { error: { message: "no" } } };
      return { body: { data: restaurant } };
    });
    view = await render(await RestaurantPage({ params: Promise.resolve({ restaurant: "r-1" }) }));
    assert.match(view.text(), /Pizza Kin/);
    assert.doesNotMatch(view.text(), /Sales this week/);
  });
});
