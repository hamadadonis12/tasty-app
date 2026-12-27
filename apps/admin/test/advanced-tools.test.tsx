/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, cookieJar, resetNext, type ApiCall } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/**
 * The close-out admin tools: live operations map, marketing, live support
 * chat, vouchers and the finance overview.
 */
let LiveMapPage: typeof import("../src/app/(console)/live-map/page.tsx").default;
let ChatsPage: typeof import("../src/app/(console)/support/chats/page.tsx").default;
let ChatPage: typeof import("../src/app/(console)/support/chats/[chat]/page.tsx").default;
let VouchersPage: typeof import("../src/app/(console)/vouchers/page.tsx").default;
let FinancePage: typeof import("../src/app/(console)/finance/overview/page.tsx").default;
let MarketingPage: typeof import("../src/app/(console)/marketing/page.tsx").default;
let CampaignPage: typeof import("../src/app/(console)/marketing/[campaign]/page.tsx").default;
let actions: typeof import("../src/lib/advanced-actions.ts");
let projection: typeof import("../src/lib/map-projection.ts");
let live: typeof import("../src/lib/live.ts");

before(async () => {
  LiveMapPage = (await import("../src/app/(console)/live-map/page.tsx")).default;
  ChatsPage = (await import("../src/app/(console)/support/chats/page.tsx")).default;
  ChatPage = (await import("../src/app/(console)/support/chats/[chat]/page.tsx")).default;
  VouchersPage = (await import("../src/app/(console)/vouchers/page.tsx")).default;
  FinancePage = (await import("../src/app/(console)/finance/overview/page.tsx")).default;
  MarketingPage = (await import("../src/app/(console)/marketing/page.tsx")).default;
  CampaignPage = (await import("../src/app/(console)/marketing/[campaign]/page.tsx")).default;
  actions = await import("../src/lib/advanced-actions.ts");
  projection = await import("../src/lib/map-projection.ts");
  live = await import("../src/lib/live.ts");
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

const key = (call: ApiCall) => call.headers["idempotency-key"] ?? call.headers["Idempotency-Key"];
const page = (data: unknown[], meta: Record<string, unknown> = {}) => ({ body: { data, meta: { page: 1, per_page: 25, total: data.length, ...meta } } });
const me = (permissions: string[]) => ({ body: { data: { user: { name: "Grace", role: "tastylife_admin", permissions } } } });
const form = (values: Record<string, string | string[]>) => {
  const f = new FormData();
  for (const [k, v] of Object.entries(values)) for (const one of Array.isArray(v) ? v : [v]) f.append(k, one);
  return f;
};

const DELIVERY = "11111111-1111-1111-1111-111111111111";
const DRIVER = "22222222-2222-2222-2222-222222222222";
const CHAT = "33333333-3333-3333-3333-333333333333";
const ORDER = "44444444-4444-4444-4444-444444444444";
const CUSTOMER = "55555555-5555-5555-5555-555555555555";

describe("the live operations map", () => {
  const board = {
    generated_at: "2026-12-12T10:00:00+00:00",
    counts: { active: 1, late: 1, waiting_for_driver: 1, online_drivers: 1, free_drivers: 1 },
    orders: [
      {
        delivery_id: DELIVERY, order_id: ORDER, order_reference: "TL-LATE1", stage: "offerPending", stage_group: "waiting",
        restaurant: "Burger Lab", branch: { name: "Gombe", lat: -4.31, lng: 15.3 }, dropoff: { area: "Kintambo", lat: -4.33, lng: 15.27 },
        driver: null, placed_at: "2026-12-12T09:40:00+00:00", dropoff_eta_at: null, updated_at: null,
        late: true, late_reason: "no_driver", minutes_late: 7, can_reassign: false, can_offer_to_driver: true,
      },
    ],
    truncated: false,
    drivers: [{ driver_id: DRIVER, name: "Patrick", vehicle_type: "moto", live_deliveries: 0, location: { lat: -4.32, lng: 15.29, recorded_at: "2026-12-12T09:59:50+00:00", age_seconds: 10, is_fresh: true } }],
    driver_positions_hidden: false,
    no_driver_after_minutes: 10,
  };

  it("draws orders and drivers, marks the late one and offers it to a free driver", async () => {
    apiAnswers((call) => (call.path.startsWith("/admin/live-operations") ? { body: { data: board } } : { body: { data: [] } }));
    view = await render(await LiveMapPage({ searchParams: Promise.resolve({ late: "1", order: DELIVERY }) }));

    assert.ok(apiCalls.some((c) => c.path === "/admin/live-operations?late_only=1"));
    assert.match(view.text(), /TL-LATE1/);
    assert.match(view.text(), /No driver, 7 min over/);
    // A real street map now (Leaflet): the map's box is on the page; Leaflet draws into it in a browser.
    assert.ok(view.get('[data-testid="live-map"]'));
    assert.match(view.text(), /Waiting for a driver/);
    assert.ok(view.get(`select[name="driver_id"] option[value="${DRIVER}"]`));
    assert.ok(view.get(`a[href="/deliveries/${DELIVERY}"]`));
  });

  it("opens a driver's card from the map and says what TastyLife does next by itself", async () => {
    const until = new Date(Date.now() + 40_000).toISOString();
    apiAnswers((call) => {
      if (call.path.startsWith("/admin/live-operations/extras")) {
        return { body: { data: { nearest: { [DELIVERY]: [] }, companies: [], pickup_wait_minutes: null, orders_per_driver: null, busy_fee: null, auto: { [DELIVERY]: { state: "offered", driver: "David K.", until } }, heat: [] } } };
      }
      return call.path.startsWith("/admin/live-operations") ? { body: { data: board } } : { body: { data: [] } };
    });
    view = await render(await LiveMapPage({ searchParams: Promise.resolve({ driver: DRIVER }) }));
    const card = view.get('[data-testid="driver-card"]');
    assert.match(card.textContent ?? "", /Patrick/);
    assert.match(card.textContent ?? "", /Call/);
    assert.match(view.text(), /Offered to David K\., answer within/);
    assert.ok(view.get('a[href*="show=heat"]'));
  });

  it("gives the order to the chosen driver with a reason and protection against a double click", async () => {
    apiAnswers(() => ({ body: { data: { delivery_id: DELIVERY } } }));
    const result = await actions.offerToDriver(null, form({ delivery: DELIVERY, driver_id: DRIVER, reason: "Closest to the restaurant" }));

    assert.equal(result.ok, true);
    const call = apiCalls.find((c) => c.path === `/admin/deliveries/${DELIVERY}/offer-to-driver`);
    assert.deepEqual(call?.body, { driver_id: DRIVER, reason: "Closest to the restaurant" });
    assert.ok(call && key(call));
  });

  it("keeps north up and distances in proportion", () => {
    const map = projection.project([{ lat: -4.3, lng: 15.3 }, { lat: -4.4, lng: 15.4 }]);
    const north = map.place({ lat: -4.3, lng: 15.35 });
    const south = map.place({ lat: -4.4, lng: 15.35 });
    assert.ok(north && south && north.y < south.y);
    assert.ok(map.widthKm > 10 && map.widthKm < 20);
    assert.equal(projection.project([]).place({ lat: 0, lng: 0 }), null);
  });

  it("listens to the support channel as well as operations", () => {
    assert.equal(live.channelAllowed("private-support"), true);
    assert.equal(live.channelAllowed("private-user.1"), false);
    assert.equal(live.concernsSupport("support_chat.changed"), true);
  });
});

describe("live support chat", () => {
  const chat = {
    id: CHAT, reference: "CH-AB12", status: "waiting", topic: "order_late", language: "en", customer_name: "Amani Kabeya",
    order: { id: ORDER, reference: "TL-77" }, assigned_to: null, assigned_to_me: false, outcome: null, opened_at: null, closed_at: null,
    timers: { first_response_due_at: "2026-12-12T10:03:00+00:00", first_responded_at: null, first_response_missed: true, waiting_since: "2026-12-12T09:55:00+00:00", reply_due_at: "2026-12-12T10:03:00+00:00", reply_overdue: true, waiting_seconds: 300 },
  };

  it("shows one inbox: chats and cases, the open conversation and the order beside it (portal redesign)", async () => {
    apiAnswers((call) => {
      if (call.path.startsWith("/auth/me")) return me(["admin.support.manage", "admin.support.refund"]);
      if (call.path.startsWith("/admin/support/inbox"))
        return { body: { data: {
          counts: { open: 2, mine: 0, waiting: 2, solved: 5 },
          items: [
            { kind: "chat", id: CHAT, name: "Amani Kabeya", party: "customer", preview: "Where is my food?", at: null, status: "waiting", topic: "order_late", language: "fr", mine: false, order: { id: ORDER, reference: "TL-77", late_minutes: 24 } },
            { kind: "case", id: "99999999-9999-4999-8999-999999999999", name: "David Kasongo", party: "driver", preview: "Customer not answering", at: null, status: "waiting", topic: "x", language: null, mine: false, order: null },
          ],
        } } };
      if (call.path.startsWith(`/admin/support/chats/${CHAT}`))
        return { body: { data: { ...chat, outcome_note: null, outcomes: ["resolved"], customer: { customer_id: "c-1", name: "Amani Kabeya", language: "fr", orders: [] },
          messages: [{ id: "m-1", author: "customer", author_name: null, body: "Où est ma commande ?", at: "2026-12-12T09:55:00+00:00" }] } } };
      return { body: { data: [] } };
    });
    view = await render(await ChatsPage({ searchParams: Promise.resolve({}) }));
    const text = view.text();

    assert.match(text, /Open 2/);
    assert.match(text, /Solved today 5/);
    assert.match(text, /David Kasongo \(driver\)/);
    assert.match(text, /TL-77 · Late 24 min/);
    assert.match(text, /Où est ma commande/);
    assert.match(text, /speaks English/);
    assert.ok(view.get(`input[name="chat"][value="${CHAT}"]`), "assign to me / reply");
    assert.ok(view.get(`a[href="/support/chats?item=case%3A99999999-9999-4999-8999-999999999999"]`));
  });

  it("shows the conversation, the customer's orders, refund and credit within the permissions", async () => {
    apiAnswers((call) => {
      if (call.path.startsWith("/auth/me")) return me(["admin.support.manage", "admin.support.refund"]);
      if (call.path.startsWith(`/admin/support/chats/${CHAT}`)) {
        return {
          body: {
            data: {
              ...chat, outcome_note: null, outcomes: ["resolved", "refund_given"],
              messages: [{ id: "m1", author: "customer", author_name: null, body: "Where is my food?", at: null }, { id: "m2", author: "system", author_name: null, body: "taken", at: null }],
              customer: { customer_id: CUSTOMER, name: "Amani Kabeya", language: "en", orders: [{ id: ORDER, reference: "TL-77", status: "delivered", restaurant: "Burger Lab", total_minor: 1700000, currency: "CDF", placed_at: null, refundable: true, paid_online_minor: 1700000 }] },
            },
          },
        };
      }
      if (call.path.startsWith("/admin/support/canned-replies")) return { body: { data: [{ id: "r1", title: "Late", body_en: "Sorry", body_fr: "Désolé", active: true }] } };
      return { body: { data: null } };
    });
    view = await render(await ChatPage({ params: Promise.resolve({ chat: CHAT }) }));

    assert.match(view.text(), /Where is my food\?/);
    assert.match(view.text(), /Taken by support/);
    assert.match(view.text(), /TL-77/);
    assert.match(view.text(), /Give back/);
    // Points need their own permission.
    assert.doesNotMatch(view.text(), /Give points/);
    assert.ok(view.get('select option[value="r1"]'));
  });

  it("gives points from a chat with the reason code the API needs (QA S3)", async () => {
    apiAnswers(() => ({ body: { data: {} } }));
    assert.equal((await actions.chatCredit(null, form({ customer: CUSTOMER, chat: CHAT, points: "30", reason: "Cold food" }))).ok, false);
    assert.equal(apiCalls.length, 0);

    assert.equal((await actions.chatCredit(null, form({ customer: CUSTOMER, chat: CHAT, points: "30", reason_code: "late_order", reason: "Cold food" }))).ok, true);
    assert.deepEqual(apiCalls.find((c) => c.path === `/admin/customers/${CUSTOMER}/goodwill`)?.body, { points: 30, reason: "Cold food", reason_code: "late_order" });
  });

  it("sends a refund with a reason and a duplicate-protection key, and closes with an outcome", async () => {
    apiAnswers(() => ({ body: { data: {} } }));
    assert.equal((await actions.chatRefund(null, form({ order: ORDER, chat: CHAT, reason: "Cold food" }))).ok, true);
    const refund = apiCalls.find((c) => c.path === `/admin/orders/${ORDER}/support-refund`);
    assert.deepEqual(refund?.body, { reason: "Cold food", chat_id: CHAT });
    assert.ok(refund && key(refund));

    assert.equal((await actions.closeChat(null, form({ chat: CHAT, outcome: "refund_given", note: "" }))).ok, true);
    assert.deepEqual(apiCalls.find((c) => c.path === `/admin/support/chats/${CHAT}/close`)?.body, { outcome: "refund_given", note: null });

    assert.equal((await actions.replyToChat(null, form({ chat: CHAT, body: "" }))).ok, false);
  });

  it("portal redesign: cancels and refunds from the order page with why, who pays and a note", async () => {
    apiAnswers(() => ({ body: { data: { status: "cancelled" } } }));
    assert.equal((await actions.cancelOrder(null, form({ order: ORDER, reason_code: "item_unavailable", who_pays: "restaurant", note: "no" }))).ok, false);
    assert.equal((await actions.cancelOrder(null, form({ order: ORDER, reason_code: "late_order", who_pays: "restaurant", note: "Out of chicken" }))).ok, false);
    assert.equal((await actions.cancelOrder(null, form({ order: ORDER, reason_code: "operations", who_pays: "nobody", note: "Out of chicken" }))).ok, false);
    assert.equal(apiCalls.length, 0);

    const done = await actions.cancelOrder(null, form({ order: ORDER, reason_code: "item_unavailable", who_pays: "restaurant", note: "Out of chicken" }));
    assert.equal(done.ok, true);
    const call = apiCalls.find((c) => c.path === `/admin/orders/${ORDER}/cancel`);
    assert.deepEqual(call?.body, { reason_code: "item_unavailable", who_pays: "restaurant", note: "Out of chicken" });
    assert.ok(call && key(call));

    // Part of an order: an amount to the wallet, no cancel.
    assert.equal((await actions.cancelOrder(null, form({ order: ORDER, reason_code: "item_unavailable", who_pays: "tastylife", note: "Fries missing", how_much: "part", amount_minor: "0" }))).ok, false);
    const part = await actions.cancelOrder(null, form({ order: ORDER, reason_code: "item_unavailable", who_pays: "tastylife", note: "Fries missing", how_much: "part", amount_minor: "300000" }));
    assert.equal(part.ok, true);
    assert.match(part.message, /wallet/);
    assert.deepEqual(apiCalls.filter((c) => c.path === `/admin/orders/${ORDER}/cancel`).at(-1)?.body, { reason_code: "item_unavailable", who_pays: "tastylife", note: "Fries missing", how_much: "part", amount_minor: 300000 });
  });
});

describe("vouchers", () => {
  const rules = {
    id: "v1", code: "GBXYZ12345", kind: "percent", percent_bps: 2000, amount_minor: 0, currency: "CDF", min_subtotal_minor: 0, max_discount_minor: null,
    starts_at: null, ends_at: null, max_uses_total: 1, max_uses_per_customer: 1, uses_count: 0, first_order_only: false, max_previous_orders: null,
    lapsed_days: 30, budget_minor: 500000, spent_minor: 100000, budget_left_minor: 400000, funded_by: "shared", restaurant_share_bps: 4000,
    restaurant: "Burger Lab", city: null, active: true,
  };
  const performance = { codes: 50, codes_used: 3, uses: 3, released: 1, customers: 3, given: [{ currency: "CDF", discount_minor: 300000, restaurant_minor: 120000, tastylife_minor: 180000 }] };

  it("lists batches with downloads and results, and codes with their budget", async () => {
    apiAnswers((call) => {
      if (call.path.startsWith("/admin/vouchers/batches")) return page([{ id: "b1", name: "Flyers Gombe", prefix: "GB", quantity: 50, active_codes: 47, created_at: null, rules, performance }]);
      if (call.path.startsWith("/admin/vouchers")) return page([{ ...rules, code: "WINBACK", performance }]);
      return page([]);
    });
    view = await render(await VouchersPage());

    assert.match(view.text(), /Flyers Gombe/);
    assert.ok(view.get('a[href="/downloads/vouchers/b1"]'));
    assert.match(view.text(), /3 of 50 codes used/);
    assert.match(view.text(), /Shared with the restaurant \(40%\)/);
    assert.match(view.text(), /Customers with no order for 30 days/);
    assert.match(view.text(), /left of/);
  });

  it("makes a batch with the rules in minor units", async () => {
    apiAnswers(() => ({ status: 201, body: { data: {} } }));
    const result = await actions.createVoucherBatch(null, form({
      name: "Flyers", prefix: "gb", quantity: "100", kind: "fixed", amount: "2000", currency: "CDF", budget: "150000", funded_by: "restaurant", restaurant_id: CUSTOMER, starts_at: "2026-12-12T10:00",
    }));
    assert.equal(result.ok, true);
    const body = apiCalls.find((c) => c.path === "/admin/vouchers/batches")?.body as Record<string, unknown>;
    assert.equal(body.amount_minor, 200000);
    assert.equal(body.budget_minor, 15000000);
    assert.equal(body.quantity, 100);
    assert.equal(body.funded_by, "restaurant");
    assert.equal(body.starts_at, "2026-12-12T10:00:00+01:00");
  });
});

describe("the finance overview", () => {
  it("shows money in and out, what is owed and drivers' cash, with a download", async () => {
    apiAnswers(() => ({
      body: {
        data: {
          from: "2026-11-12T10:00:00+00:00", to: "2026-12-12T10:00:00+00:00",
          money_in: { mobile_money: [{ currency: "CDF", provider: "mpesa", count: 2, amount_minor: 1300000 }], driver_cash_collected: [], driver_cash_handed_in: [] },
          money_out: { refunds: [{ currency: "CDF", count: 1, amount_minor: 300000 }], refunds_owed: [], restaurant_payouts: [], driver_payouts: [] },
          commission: [{ currency: "CDF", orders: 4, food_sales_minor: 8000000, commission_minor: 1200000 }],
          restaurant_payouts_due: [{ currency: "CDF", count: 1, amount_minor: 800000 }],
          driver_cash: { totals: [{ currency: "CDF", drivers: 1, held_minor: 300000 }], drivers: [{ driver_id: DRIVER, name: "Patrick", currency: "CDF", held_minor: 300000, last_hand_in_at: null }], truncated: false },
        },
      },
    }));
    view = await render(await FinancePage({ searchParams: Promise.resolve({ from: "2026-11-12", to: "bad" }) }));

    assert.ok(apiCalls.some((c) => c.path === "/admin/finance/overview?from=2026-11-12"));
    assert.match(view.text(), /mpesa/);
    assert.match(view.text(), /Patrick/);
    assert.match(view.text(), /held by one driver/);
    assert.ok(view.get('a[href="/downloads/finance-overview?from=2026-11-12"]'));
  });
});

describe("marketing", () => {
  it("lists campaigns and segments and builds a campaign with A/B variants", async () => {
    apiAnswers((call) => {
      if (call.path.startsWith("/admin/marketing/campaigns")) {
        return page([{ id: "c1", name: "Weekend treat", type: "one_off", trigger: null, trigger_delay: null, status: "running", segment: null, channels: { push: true, inbox: true, sms: false }, image_url: null, deep_link: null, send_at: null, recurrence: null, recurrence_ends_at: null, next_run_at: null, respect_quiet_hours: true, quiet_start: 1260, quiet_end: 480, frequency_cap: 3, launched_at: null, created_at: null, totals: { targeted: 10, sent: 8, waiting: 1, capped: 1, skipped: 0, delivered: 7, opened: 3 } }]);
      }
      if (call.path.startsWith("/admin/marketing/segments")) return { body: { data: [{ id: "s1", name: "Quiet in Gombe", rules: { lapsed_days: 30 }, updated_at: null }] } };
      if (call.path.startsWith("/admin/marketing/audience-preview")) return { body: { data: { people: 42, with_app: 40 } } };
      return { body: { data: [] } };
    });
    view = await render(await MarketingPage());

    assert.match(view.text(), /Weekend treat/);
    assert.match(view.text(), /8 sent · 7 delivered · 3 opened/);
    assert.match(view.text(), /Quiet in Gombe/);

    apiAnswers(() => ({ status: 201, body: { data: {} } }));
    const bad = await actions.createCampaign(null, form({ name: "Test", type: "one_off", split_A: "60", title_en_A: "Hi", body_en_A: "x", title_fr_A: "Salut", body_fr_A: "y", split_B: "30", title_en_B: "Hey", body_en_B: "x", title_fr_B: "Coucou", body_fr_B: "y" }));
    assert.equal(bad.ok, false);

    const good = await actions.createCampaign(null, form({ name: "Test", type: "one_off", channel_push: "on", respect_quiet_hours: "on", quiet_start: "21:00", quiet_end: "08:00", split_A: "50", title_en_A: "Hi {first_name}", body_en_A: "x", title_fr_A: "Salut", body_fr_A: "y", split_B: "50", title_en_B: "Hey", body_en_B: "x", title_fr_B: "Coucou", body_fr_B: "y" }));
    assert.equal(good.ok, true);
    const body = apiCalls.find((c) => c.path === "/admin/marketing/campaigns" && c.method === "POST")?.body as Record<string, unknown>;
    assert.equal((body.variants as unknown[]).length, 2);
    assert.equal(body.quiet_start, 1260);
    assert.equal(body.channel_sms, false);
  });

  it("turns the rule form into rules, leaving out what was not filled in", async () => {
    const rules = await actions.rulesFromForm(form({ languages: ["fr"], lapsed_days: "30", spend_min: "100", min_orders: "" }));
    assert.deepEqual(rules, { languages: ["fr"], lapsed_days: 30, spend_min: 10000, spend_currency: "CDF" });
  });

  it("shows a campaign's results per variant and hides launch without the send permission", async () => {
    apiAnswers((call) => {
      if (call.path.startsWith("/auth/me")) return me(["admin.marketing.manage"]);
      return {
        body: {
          data: {
            id: "c1", name: "Weekend treat", type: "one_off", trigger: null, trigger_delay: null, status: "draft", segment: null, channels: { push: true, inbox: true, sms: false }, image_url: null, deep_link: null,
            send_at: null, recurrence: null, recurrence_ends_at: null, next_run_at: null, respect_quiet_hours: true, quiet_start: 1260, quiet_end: 480, frequency_cap: 3, launched_at: null, created_at: null,
            results: { targeted: 0, sent: 0, waiting: 0, capped: 0, skipped: 0, delivered: 0, opened: 0, ordered_24h: 0, orders_24h: 0, order_totals_24h: {} },
            variants: [{ code: "A", split_percent: 100, title_en: "Hi", body_en: "Free delivery", title_fr: "Salut", body_fr: "Livraison gratuite", results: { targeted: 0, sent: 0, waiting: 0, capped: 0, skipped: 0, delivered: 0, opened: 0 } }],
            runs: [],
          },
        },
      };
    });
    view = await render(await CampaignPage({ params: Promise.resolve({ campaign: "c1" }) }));

    assert.match(view.text(), /Free delivery/);
    assert.match(view.text(), /21:00–08:00/);
    assert.match(view.text(), /Send a test to the staff list/);
    assert.doesNotMatch(view.text(), /\bLaunch\b/);
    assert.match(view.text(), /needs the permission to send messages to many people/);
  });
});
