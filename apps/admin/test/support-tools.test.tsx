/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, resetNext, revalidated, type ApiCall } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/**
 * Customer lookup, goodwill points, list downloads, business figures and
 * messages to many people (tracker G-129, G-82, G-74, G-127/#51).
 */
let CustomerPage: typeof import("../src/app/(console)/customers/[customer]/page.tsx").default;
let CustomersPage: typeof import("../src/app/(console)/customers/page.tsx").default;
let AnalyticsPage: typeof import("../src/app/(console)/analytics/page.tsx").default;
let MessagesPage: typeof import("../src/app/(console)/messages/page.tsx").default;
let support: typeof import("../src/lib/support-actions.ts");
let exportsLib: typeof import("../src/lib/exports.ts");
let exportRoute: typeof import("../src/app/exports/[kind]/route.ts");

before(async () => {
  CustomerPage = (await import("../src/app/(console)/customers/[customer]/page.tsx")).default;
  CustomersPage = (await import("../src/app/(console)/customers/page.tsx")).default;
  AnalyticsPage = (await import("../src/app/(console)/analytics/page.tsx")).default;
  MessagesPage = (await import("../src/app/(console)/messages/page.tsx")).default;
  support = await import("../src/lib/support-actions.ts");
  exportsLib = await import("../src/lib/exports.ts");
  exportRoute = await import("../src/app/exports/[kind]/route.ts");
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

/** Header names arrive as written or lower-cased, depending on the Headers in use. */
const key = (call: ApiCall) => call.headers["idempotency-key"] ?? call.headers["Idempotency-Key"];

const CUSTOMER = "11111111-2222-3333-4444-555555555555";
const page = (data: unknown[]) => ({ body: { data, meta: { page: 1, per_page: 10, total: data.length } } });

function me(permissions: string[]) {
  return { body: { data: { user: { name: "Grace", role: "tastylife_admin", permissions } } } };
}

function profile(overrides: Record<string, unknown> = {}) {
  return {
    id: CUSTOMER,
    name: "Didier Mbuyi",
    phone: "••••••••4567",
    email: "didier@example.cd",
    status: "active",
    joined_at: "2026-10-01T09:00:00+00:00",
    first_name: "Didier",
    last_name: "Mbuyi",
    phone_verified: true,
    account: { id: "aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee", deleted: false, deleted_at: null, suspended: false, suspended_reason: null, suspended_at: null, last_login_at: null },
    saved_addresses: 2,
    notifications: { order_updates: true, offers: false },
    orders: { total: 3, delivered: 2, cancelled: 1, last_placed_at: "2026-12-01T09:00:00+00:00", spent: [{ currency: "CDF", orders: 2, total_centimes: 2200000 }] },
    loyalty: { balance: 310, tier: "Bronze", goodwill_last_30_days: 0, goodwill_max_per_grant: 50000, goodwill_max_per_30_days: 100000 },
    disputes: [{ id: "d-1", order_reference: "TL-77", opened_by: "customer", reason_code: "missing_items", status: "open", opened_at: null }],
    support_cases: [{ id: "c-1", reference: "SC-1001", topic_code: "late", priority: "normal", status: "open", order_reference: null, opened_at: null }],
    ...overrides,
  };
}

function customerApi(permissions: string[]) {
  return (call: ApiCall) => {
    if (call.path.startsWith("/auth/me")) return me(permissions);
    if (call.path.startsWith(`/admin/customers/${CUSTOMER}/loyalty`)) {
      return page([
        { id: "l-1", reason: "goodwill", points: 500, note: "Late order", note_code: null, goodwill_reason: "missing_item", order_id: null, order_reference: null, by: "Grace", occurred_at: null },
        { id: "l-2", reason: "reversed", points: 40, note: null, note_code: "item_taken_off", order_id: "o-1", order_reference: "TL-77", by: null, occurred_at: null },
      ]);
    }
    if (call.path.startsWith(`/admin/customers/${CUSTOMER}`)) return { body: { data: profile() } };
    if (call.path.startsWith("/admin/orders")) {
      return page([{ id: "o-1", reference: "TL-77", status: "delivered", status_label: "Delivered", restaurant: "Chez Mama", branch: null, customer_name: "Didier", item_count: 2, total_centimes: 1100000, currency: "CDF", placed_at: null }]);
    }
    return { body: { data: null } };
  };
}

describe("a customer's page (G-129)", () => {
  it("shows the profile, their orders linked to the order page, points with who gave them, and their problems", async () => {
    apiAnswers(customerApi(["admin.order.view", "admin.customer.credit", "admin.owner.manage"]));
    view = await render(await CustomerPage({ params: Promise.resolve({ customer: CUSTOMER }), searchParams: Promise.resolve({}) }));

    assert.ok(apiCalls.some((c) => c.path.startsWith(`/admin/orders?customer_id=${CUSTOMER}`)));
    assert.match(view.text(), /Didier Mbuyi/);
    // The number masked, with no "Show number" for an administrator not
    // allowed to see it in full; saying that looking is recorded (NF-169).
    assert.match(view.text(), /••••••••4567/);
    assert.doesNotMatch(view.text(), /Show number/);
    assert.match(view.text(), /recorded in the audit trail/);
    assert.match(view.text(), /Points they can spend/);
    assert.match(view.text(), /310/);
    assert.ok(view.get('a[href="/orders/o-1"]'));
    assert.match(view.text(), /Goodwill gift from support/);
    // The reason the customer was told (plan S5).
    assert.match(view.text(), /Missing item/);
    assert.match(view.text(), /by Grace/);
    // A note the system wrote is worded, never shown as its code (PR #60 review).
    assert.match(view.text(), /Returned: an item was taken off the order/);
    assert.doesNotMatch(view.text(), /item_taken_off/);
    assert.doesNotMatch(view.text(), /Returned from a cancelled order/);
    assert.ok(view.get('a[href="/disputes/d-1"]'));
    assert.ok(view.get('a[href="/support/c-1"]'));
    // Both actions are there for someone allowed to use them.
    assert.match(view.text(), /Give goodwill points/);
    // The reason is a required choice, with nothing chosen to start with.
    const reason = view.get('select[name="reason_code"]') as HTMLSelectElement;
    assert.equal(reason.required, true);
    assert.equal(reason.value, "");
    assert.deepEqual(
      [...reason.querySelectorAll("option")].map((o) => o.getAttribute("value")),
      ["", "late_order", "missing_item", "wrong_item", "quality", "other"],
    );
    // No discount code from here without the right to manage codes (plan A2).
    assert.equal(view.container.querySelector('a[href^="/vouchers?customer="]'), null);
    assert.ok(view.get('input[name="user"][value="aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee"]'));
  });

  it("links to a discount code for this customer for an administrator who manages codes (plan A2)", async () => {
    apiAnswers(customerApi(["admin.order.view", "admin.growth.manage"]));
    view = await render(await CustomerPage({ params: Promise.resolve({ customer: CUSTOMER }), searchParams: Promise.resolve({}) }));

    assert.ok(view.get(`a[href="/vouchers?customer=${CUSTOMER}#new-code"]`));
    assert.match(view.text(), /Give this customer a discount code/);
  });

  it("hides the gift and the account controls from an administrator without those rights", async () => {
    apiAnswers(customerApi(["admin.order.view"]));
    view = await render(await CustomerPage({ params: Promise.resolve({ customer: CUSTOMER }), searchParams: Promise.resolve({}) }));

    assert.doesNotMatch(view.text(), /Give goodwill points/);
    assert.match(view.text(), /You do not have the right to suspend or reinstate accounts/);
  });

  it("shows a deleted account as deleted, with no account actions and no points to give (NF-166)", async () => {
    apiAnswers((call) =>
      call.path.startsWith(`/admin/customers/${CUSTOMER}`) && !call.path.includes("/loyalty")
        ? {
            body: {
              data: profile({
                name: "Deleted customer",
                phone: null,
                email: null,
                status: "deleted",
                account: {
                  id: "aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee", deleted: true, deleted_at: "2026-12-01T09:00:00+00:00", suspended: true,
                  suspended_reason: "Account deleted by the customer", suspended_at: "2026-12-01T09:00:00+00:00", last_login_at: null,
                },
              }),
            },
          }
        : customerApi(["admin.order.view", "admin.customer.credit", "admin.owner.manage"])(call),
    );
    view = await render(await CustomerPage({ params: Promise.resolve({ customer: CUSTOMER }), searchParams: Promise.resolve({}) }));

    assert.match(view.text(), /Deleted/);
    assert.match(view.text(), /deleted their account on/);
    assert.doesNotMatch(view.text(), /Suspended since/);
    assert.doesNotMatch(view.text(), /Give goodwill points/);
    assert.equal(view.container.querySelector('input[name="user"]'), null);
  });

  it("leaves out disputes and support requests the API did not send (review L1)", async () => {
    apiAnswers((call) =>
      call.path.startsWith(`/admin/customers/${CUSTOMER}`) && !call.path.includes("/loyalty")
        ? { body: { data: profile({ disputes: null, support_cases: null }) } }
        : customerApi(["admin.order.view"])(call),
    );
    view = await render(await CustomerPage({ params: Promise.resolve({ customer: CUSTOMER }), searchParams: Promise.resolve({}) }));

    assert.doesNotMatch(view.text(), /Disputes and support requests/);
    assert.match(view.text(), /Didier Mbuyi/);
  });

  it("says why when the customer cannot be loaded", async () => {
    apiAnswers((call) => (call.path.startsWith("/auth/me") ? me([]) : apiError(404, "NOT_FOUND", "Nothing with that id.")));
    view = await render(await CustomerPage({ params: Promise.resolve({ customer: CUSTOMER }), searchParams: Promise.resolve({}) }));

    assert.match(view.text(), /Nothing with that id\./);
  });

  it("searches by what was typed and offers the download to those allowed", async () => {
    apiAnswers((call) =>
      call.path.startsWith("/auth/me")
        ? me(["admin.order.view", "admin.data.export"])
        : { body: { data: {
            counts: { all: 48210, week: 9840, vip: 612, watch: 23, blocked: 41 },
            needs_search: false,
            rows: [{ id: CUSTOMER, name: "Didier Mbuyi", phone: "••••••••4567", orders: 9, spent_minor: 20100000, refunds_30_days: 5, tag: "watch" }],
            selected: null,
            currency: "CDF",
          } } },
    );
    view = await render(await CustomersPage({ searchParams: Promise.resolve({ q: "089 123 4567" }) }));

    assert.equal(apiCalls.find((c) => c.path.startsWith("/admin/customers"))!.path, "/admin/customers/board?q=089+123+4567");
    assert.ok(view.get(`a[href="/customers?q=089+123+4567&c=${CUSTOMER}"]`));
    assert.match(view.text(), /All 48,210/);
    assert.match(view.text(), /5 refunds in 30 days/);
    assert.match(view.text(), /201 000 FC/);
    // The API shortens phone numbers in lists (NF-169); the page says where the full ones are.
    assert.match(view.text(), /••••••••4567/);
    assert.match(view.text(), /“Show number”/);
    const download = view.get('form[action="/exports/customers"]');
    assert.ok(download.querySelector('input[name="q"][value="089 123 4567"]'));
    assert.equal(download.querySelector('input[name="contacts"]'), null);
  });

  it("asks for a search instead of listing everyone, and opens one customer beside the list", async () => {
    apiAnswers((call) =>
      call.path.startsWith("/auth/me")
        ? me(["admin.order.view", "admin.contact.reveal", "admin.support.manage", "admin.customer.credit"])
        : call.path === `/admin/customers/${CUSTOMER}`
          ? { body: { data: { id: CUSTOMER, name: "Ruth Mbuyi", account: { id: "u-9", suspended: false, deleted: false }, loyalty: { goodwill_last_30_days: 0, goodwill_max_per_grant: 500, goodwill_max_per_30_days: 2000 } } } }
          : { body: { data: {
            counts: { all: 3, week: 1, vip: 1, watch: 0, blocked: 0 },
            needs_search: true,
            rows: [],
            selected: {
              id: CUSTOMER, name: "Ruth Mbuyi", phone: "••••••••9021", orders: 31, spent_minor: 104050000, refunds_30_days: 0, tag: "vip",
              joined_at: "2025-03-02T10:00:00Z", wallet_minor: 1250000,
              last_orders: [{ id: "o-1", reference: "TL-8502", status: "delivered", restaurant: "Pizza Kin", refunded_minor: 600000 }],
              cases: [],
            },
            currency: "CDF",
          } } },
    );
    view = await render(await CustomersPage({ searchParams: Promise.resolve({ c: CUSTOMER }) }));
    const text = view.text();

    assert.match(text, /Search to see customers/);
    assert.match(text, /Customer since March 2025/);
    assert.match(text, /1\.04 M FC/);
    assert.match(text, /12 500 FC/);
    assert.match(text, /TL-8502 · Pizza Kin/);
    assert.match(text, /Refunded 6 000 FC/);
    // Chat, Give points and Block account act in the panel itself.
    const buttons = [...view.container.querySelectorAll("button")].map((b) => b.textContent?.trim());
    for (const label of ["Chat", "Give points", "Block account"]) assert.ok(buttons.includes(label), label);
    assert.ok(view.get(`a[href="/customers/${CUSTOMER}"]`));
  });

  it("offers phone numbers and emails in the download to an administrator allowed them (NF-169)", async () => {
    apiAnswers((call) =>
      call.path.startsWith("/auth/me")
        ? me(["admin.order.view", "admin.data.export", "admin.customer.contact.export"])
        : { body: { data: { counts: { all: 1, week: 0, vip: 0, watch: 0, blocked: 0 }, needs_search: false, rows: [], selected: null, currency: "CDF" } } },
    );
    view = await render(await CustomersPage({ searchParams: Promise.resolve({ q: "mbuyi" }) }));

    const box = view.get('form[action="/exports/customers"] input[name="contacts"]') as HTMLInputElement;
    assert.equal(box.type, "checkbox");
    assert.equal(box.checked, false);
  });
});

describe("goodwill points (G-129)", () => {
  const form = (fields: Record<string, string>) => {
    const data = new FormData();
    for (const [k, v] of Object.entries(fields)) data.set(k, v);
    return data;
  };

  it("sends the points and reason with a key that is the same for the same form", async () => {
    apiAnswers(() => ({ status: 201, body: { data: { id: "l-1", points: 500, balance: 810 } } }));
    const fields = { customer: CUSTOMER, points: "500", reason: "Order arrived late", reason_code: "late_order", form_id: "form-1" };

    const result = await support.giveGoodwill(null, form(fields));
    await support.giveGoodwill(null, form(fields));
    await support.giveGoodwill(null, form({ ...fields, form_id: "form-2" }));

    assert.deepEqual(result, { ok: true, message: "500 points given. They now have 810 points." });
    assert.equal(apiCalls[0].path, `/admin/customers/${CUSTOMER}/goodwill`);
    assert.deepEqual(apiCalls[0].body, { points: 500, reason: "Order arrived late", reason_code: "late_order" });
    assert.equal(key(apiCalls[0]), key(apiCalls[1]));
    assert.notEqual(key(apiCalls[0]), key(apiCalls[2]));
    assert.ok(revalidated.includes(`/customers/${CUSTOMER}`));
  });

  it("asks for a reason and passes on the API's limit", async () => {
    const short = await support.giveGoodwill(null, form({ customer: CUSTOMER, points: "10", reason: "late", reason_code: "late_order" }));
    assert.equal(short.ok, false);
    assert.equal(apiCalls.length, 0);

    // Plan S5: a reason from the list too, before anything is sent.
    const unchosen = await support.giveGoodwill(null, form({ customer: CUSTOMER, points: "10", reason: "Order arrived late" }));
    assert.deepEqual(unchosen, { ok: false, message: "Choose the reason from the list." });
    const madeUp = await support.giveGoodwill(null, form({ customer: CUSTOMER, points: "10", reason: "Order arrived late", reason_code: "because" }));
    assert.equal(madeUp.ok, false);
    assert.equal(apiCalls.length, 0);

    apiAnswers(() => apiError(422, "VALIDATION_FAILED", "Check the form.", { points: ["Give between 1 and 50000 points at a time."] }));
    const refused = await support.giveGoodwill(null, form({ customer: CUSTOMER, points: "60000", reason: "Very late order", reason_code: "quality" }));
    assert.equal(refused.ok, false);
    assert.match(refused.message, /Give between 1 and 50000 points at a time\./);
  });
});

describe("messages to many people (G-127, #51)", () => {
  const form = (fields: Record<string, string>) => {
    const data = new FormData();
    for (const [k, v] of Object.entries(fields)) data.set(k, v);
    return data;
  };
  const message = { audience: "customers", kind: "offers", title_en: "Free delivery", body_en: "Today only.", title_fr: "Livraison offerte", body_fr: "Aujourd’hui seulement.", form_id: "f-1" };

  it("needs both languages", async () => {
    const result = await support.sendBroadcast(null, form({ ...message, title_fr: "" }));
    assert.equal(result.ok, false);
    assert.equal(apiCalls.length, 0);
  });

  it("counts first, then sends what was written; drivers only get service messages", async () => {
    apiAnswers((call) =>
      call.path.startsWith("/admin/broadcasts/preview")
        ? { body: { data: { people: 120, with_app: 80, kind: "service" } } }
        : { status: 202, body: { data: { id: "b-1", status: "queued", expected_recipients: 120 } } },
    );

    const preview = await support.previewBroadcast(null, form({ ...message, audience: "drivers" }));
    assert.equal(apiCalls[0].path, "/admin/broadcasts/preview?audience=drivers&kind=service");
    assert.match(preview.message, /120 people would receive it; 80 of them/);

    const sent = await support.sendBroadcast(null, form(message));
    assert.equal(sent.ok, true);
    assert.equal(apiCalls[1].method, "POST");
    assert.deepEqual(apiCalls[1].body, {
      audience: "customers", kind: "offers", title_en: "Free delivery", body_en: "Today only.", title_fr: "Livraison offerte", body_fr: "Aujourd’hui seulement.",
    });
    assert.ok(key(apiCalls[1]));
  });

  it("carries on a message that stopped, with a retry key (review M1)", async () => {
    apiAnswers(() => ({ status: 202, body: { data: { id: CUSTOMER, status: "sending", recipients: 10 } } }));

    const result = await support.resumeBroadcast(null, form({ broadcast: CUSTOMER, form_id: "f-9" }));

    assert.equal(result.ok, true);
    assert.equal(apiCalls[0].path, `/admin/broadcasts/${CUSTOMER}/resume`);
    assert.ok(key(apiCalls[0]));
    assert.ok(revalidated.includes("/messages"));
  });

  it("lists what was sent and how far it went", async () => {
    apiAnswers((call) =>
      call.path.startsWith("/customer/cities")
        ? { body: { data: [{ id: "c-1", name: "Kinshasa" }] } }
        : page([{
            id: "b-1", audience: "customers", kind: "offers", city: null, title_en: "Free delivery", body_en: "Today only.", title_fr: "Livraison offerte",
            body_fr: "Aujourd’hui seulement.", status: "failed", expected_recipients: 120, recipients: 118, phones: 90, sent_by: "Grace", created_at: null, finished_at: null,
            progress_at: null, stalled: false,
          }]),
    );
    view = await render(await MessagesPage({ searchParams: Promise.resolve({}) }));

    assert.match(view.text(), /Free delivery/);
    assert.match(view.text(), /118 of 120 people · 90 phones/);
    // A message that stopped can be carried on.
    assert.ok(view.byText("Carry on sending", "button"));
    assert.ok(view.get('select[name="city_id"] option[value="c-1"]'));
  });

  it("offers to carry on a message going out only when the API says it stalled (NF-165)", async () => {
    const row = (id: string, stalled: boolean) => ({
      id, audience: "customers", kind: "offers", city: null, title_en: `Message ${id}`, body_en: "Today only.", title_fr: `Message ${id}`,
      body_fr: "Aujourd’hui seulement.", status: "sending", expected_recipients: 50000, recipients: 20000, phones: 15000, sent_by: "Grace",
      // Started hours ago: a large message still making progress is not stalled.
      created_at: "2026-12-09T06:00:00+00:00", finished_at: null, progress_at: "2026-12-09T09:58:00+00:00", stalled,
    });
    apiAnswers((call) => (call.path.startsWith("/customer/cities") ? { body: { data: [] } } : page([row("b-live", false)])));
    view = await render(await MessagesPage({ searchParams: Promise.resolve({}) }));
    assert.doesNotMatch(view.text(), /Carry on sending/);
    assert.doesNotMatch(view.text(), /No progress for a while/);
    await view.unmount();

    resetNext();
    cookieJar.set("tastylife_admin_session", { value: "tok-1" });
    cookieJar.set("tastylife_lang", { value: "en" });
    apiAnswers((call) => (call.path.startsWith("/customer/cities") ? { body: { data: [] } } : page([row("b-stuck", true)])));
    view = await render(await MessagesPage({ searchParams: Promise.resolve({}) }));
    assert.ok(view.byText("Carry on sending", "button"));
    assert.match(view.text(), /No progress for a while/);
  });
});

describe("the business figures (G-82, G-74)", () => {
  it("says what each figure means, without statistics words", async () => {
    apiAnswers((call) =>
      call.path.startsWith("/customer/cities")
        ? { body: { data: [] } }
        : {
            body: {
              data: {
                period: { from: "2026-12-06", to: "2026-12-08", days: 3, timezone: "Africa/Kinshasa", city: null },
                totals: { orders: 6, delivered: 3, cancelled: 2, other: 1, delivered_percent: 50, cancelled_percent: 33 },
                per_day: [{ date: "2026-12-06", orders: 2, delivered: 2, cancelled: 0 }, { date: "2026-12-07", orders: 4, delivered: 1, cancelled: 2 }],
                average_order_value: [{ currency: "CDF", orders: 2, total_centimes: 3000000, average_centimes: 1500000 }],
                customers: { ordered: 2, new: 1, returning: 1, new_percent: 50 },
                top_restaurants: [{ id: "r-1", name: "Chez Mama", delivered: 2, sales: [{ currency: "CDF", total_centimes: 3000000 }] }],
                delivery_time: { orders: 2, average_minutes: 40, quick_minutes: 45, quick_percent: 100 },
                cancellation_reasons: [{ code: "no_driver", label: "No driver was available", orders: 1, percent: 50 }],
              },
            },
          },
    );
    view = await render(await AnalyticsPage({ searchParams: Promise.resolve({ from: "2026-12-06", to: "2026-12-08" }) }));

    assert.equal(apiCalls[0].path, "/admin/analytics?from=2026-12-06&to=2026-12-08");
    const text = view.text();
    assert.match(text, /40 minutes on average/);
    assert.match(text, /100 % of them arrived within 45 minutes/);
    assert.match(text, /2 people ordered: 1 for the very first time/);
    assert.match(text, /No driver was available/);
    assert.match(text, /Chez Mama/);
    assert.doesNotMatch(text, /median|percentile|mean\b/i);
  });
});

describe("downloading a list (G-129)", () => {
  it("passes on only the list's own filters and streams the file", async () => {
    const { NextRequest } = await import("next/server");
    apiAnswers(() => ({ body: { data: "csv" } }));

    const response = await exportRoute.GET(
      new NextRequest("http://localhost/exports/orders?status=delivered&from=2026-12-01&to=2026-12-08&token=evil&separator=semicolon"),
      { params: Promise.resolve({ kind: "orders" }) },
    );

    assert.equal(response.status, 200);
    assert.equal(apiCalls[0].path, "/admin/exports/orders?status=delivered&from=2026-12-01&to=2026-12-08&separator=semicolon");

    // Contact details only for the lists that have them (NF-169).
    await exportRoute.GET(new NextRequest("http://localhost/exports/orders?from=2026-12-01&to=2026-12-08&contacts=1"), { params: Promise.resolve({ kind: "orders" }) });
    await exportRoute.GET(new NextRequest("http://localhost/exports/drivers?contacts=1"), { params: Promise.resolve({ kind: "drivers" }) });
    assert.equal(apiCalls[1].path, "/admin/exports/orders?from=2026-12-01&to=2026-12-08&contacts=1");
    assert.equal(apiCalls[2].path, "/admin/exports/drivers");
    assert.equal(apiCalls[0].headers.authorization ?? apiCalls[0].headers.Authorization, "Bearer tok-1");
    assert.equal(response.headers.get("Cache-Control"), "no-store, private");
  });

  it("says why the API refused instead of downloading an error", async () => {
    const { NextRequest } = await import("next/server");
    apiAnswers(() => apiError(422, "VALIDATION_FAILED", "Check the form.", { to: ["Choose a period of at most 92 days."] }));

    const response = await exportRoute.GET(new NextRequest("http://localhost/exports/orders"), { params: Promise.resolve({ kind: "orders" }) });

    assert.equal(response.status, 422);
    assert.match(await response.text(), /Choose a period of at most 92 days\./);
  });

  it("knows which lists exist and suggests the last thirty days", async () => {
    const { NextRequest } = await import("next/server");
    const response = await exportRoute.GET(new NextRequest("http://localhost/exports/users"), { params: Promise.resolve({ kind: "users" }) });
    assert.equal(response.status, 404);

    assert.equal(exportsLib.isExportKind("drivers"), true);
    assert.equal(exportsLib.isExportKind("toString"), false);
    assert.deepEqual(exportsLib.lastThirtyDays(new Date("2026-12-08T10:00:00Z")), { from: "2026-11-09", to: "2026-12-08" });
  });
});
