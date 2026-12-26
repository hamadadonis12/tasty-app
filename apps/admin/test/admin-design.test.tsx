/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, cookieJar, resetNext, revalidated, type ApiCall } from "./support/next.ts";
import { click, render, type Rendered } from "./support/dom.tsx";

/**
 * The admin console's enterprise design (admin design close-out): the
 * operations home, the shared page parts, dark mode, and the new screens
 * (restaurant offers, reported reviews, branch auto-accept, zones in
 * marketing segments).
 */
type Page<P> = (props: P) => Promise<React.ReactElement>;

let OverviewPage: Page<Record<string, never>>;
let OffersPage: Page<{ searchParams: Promise<{ review?: string; page?: string }> }>;
let ReviewsPage: Page<{ searchParams: Promise<{ page?: string }> }>;
let RestaurantPage: Page<{ params: Promise<{ restaurant: string }> }>;
let overview: typeof import("../src/lib/overview.ts");
let theme: typeof import("../src/lib/theme.ts");
let actions: typeof import("../src/lib/review-actions.ts");
let advanced: typeof import("../src/lib/advanced-actions.ts");
let ui: typeof import("../src/components/page.tsx");
let Tabs: typeof import("../src/components/tabs.tsx").Tabs;
let charts: typeof import("../src/components/charts.tsx");

before(async () => {
  OverviewPage = (await import("../src/app/(console)/page.tsx")).default as unknown as Page<Record<string, never>>;
  OffersPage = (await import("../src/app/(console)/offers/page.tsx")).default as unknown as typeof OffersPage;
  ReviewsPage = (await import("../src/app/(console)/reviews/page.tsx")).default as unknown as typeof ReviewsPage;
  RestaurantPage = (await import("../src/app/(console)/restaurants/[restaurant]/page.tsx")).default as unknown as typeof RestaurantPage;
  overview = await import("../src/lib/overview.ts");
  theme = await import("../src/lib/theme.ts");
  actions = await import("../src/lib/review-actions.ts");
  advanced = await import("../src/lib/advanced-actions.ts");
  ui = await import("../src/components/page.tsx");
  ({ Tabs } = await import("../src/components/tabs.tsx"));
  charts = await import("../src/components/charts.tsx");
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

const OFFER = "11111111-1111-4111-8111-111111111111";
const RATING = "22222222-2222-4222-8222-222222222222";
const BRANCH = "33333333-3333-4333-8333-333333333333";
const RESTAURANT = "44444444-4444-4444-8444-444444444444";
const ZONE = "55555555-5555-4555-8555-555555555555";

const form = (values: Record<string, string | string[]>) => {
  const f = new FormData();
  for (const [k, v] of Object.entries(values)) for (const one of Array.isArray(v) ? v : [v]) f.append(k, one);
  return f;
};
const page = (data: unknown[], meta: Record<string, unknown> = {}) => ({ body: { data, meta: { page: 1, per_page: 25, total: data.length, ...meta } } });

function summary(overrides: Partial<import("../src/lib/overview.ts").DashboardSummary> = {}) {
  return {
    generated_at: "2026-12-09T11:00:00+00:00",
    currency: "CDF",
    timezone: "Africa/Kinshasa",
    today: { orders: 12, gmv_minor: 1_320_000_00, delivered: 9, cancelled: 2, average_delivery_minutes: 31 },
    same_day_last_week: { orders: 10, gmv_minor: 1_100_000_00, delivered: 9, cancelled: 1, average_delivery_minutes: 35 },
    live: { active_orders: 4, late_orders: 2, waiting_for_driver: 1, online_drivers: 6, free_drivers: 3 },
    by_hour: {
      today: Array.from({ length: 13 }, (_, hour) => ({ hour, orders: hour === 11 ? 5 : 0 })),
      same_day_last_week: Array.from({ length: 24 }, (_, hour) => ({ hour, orders: hour === 12 ? 4 : 0 })),
    },
    support: { open_cases: 3, waiting_chats: 1 },
    late_orders: [{ delivery_id: "d-late", order_reference: "TL-LATE", restaurant: "Burger Lab", late_reason: "no_driver", minutes_late: 7 }],
    queues: {
      drivers_kyc: 2,
      restaurant_documents: 0,
      driver_payout_accounts: 1,
      restaurant_payout_accounts: 0,
      offers_to_review: 3,
      reported_reviews: 1,
      network_requests: 4,
    },
    ...overrides,
  };
}

const dashboard = {
  orders: { live: 4, delivered_today: 9, cancelled_today: 2 },
  deliveries: { in_flight: 3, stuck: 1, unassigned: 1 },
  drivers: { online: 6, offline: 2, awaiting_kyc: 2, stale_location: 0 },
  dispatch: { offers_today: 10, accepted_today: 8, acceptance_rate: 80, failed_attempts_today: 0 },
  attention: { failed_deliveries: 0, risk_flags: 0, orders_on_hold: 0, restaurant_applications: 0, restaurants_ready_to_open: 0, documents_expiring: 0 },
  restaurants: { active: 4, pending: 0, suspended: 0 },
  promotions: { active: 1, scheduled: 0 },
  currency: "CDF",
  earnings: { paid_today_centimes: 150000, paid_today_by_currency: { CDF: 150000 }, entries_today: 1 },
  trend: [{ date: "2026-12-09", orders: 12, delivered: 9, revenue_centimes: 100000 }],
  top_restaurants: [],
};

const me = (permissions: string[]) => ({ body: { data: { user: { name: "Grace", role: "tastylife_admin", permissions } } } });

function overviewApi(permissions: string[], pos: unknown[] = []) {
  return (call: ApiCall) => {
    const path = call.path.split("?")[0];
    if (path === "/auth/me") return me(permissions);
    if (path === "/admin/dashboard/summary") return { body: { data: summary() } };
    if (path === "/admin/dashboard") return { body: { data: dashboard } };
    if (call.path === "/admin/integrations") return { body: { data: { connections: pos, providers: [], event_types: [], branches: [], webhooks_enabled: true } } };
    return { body: { data: null } };
  };
}

describe("the operations home", () => {
  it("compares today with the same weekday last week, with the right colour for each figure", () => {
    assert.deepEqual(overview.compare(12, 10, true), { percent: 20, direction: "up", good: true });
    // More cancellations is bad; a shorter delivery is good.
    assert.deepEqual(overview.compare(2, 1, false), { percent: 100, direction: "up", good: false });
    assert.deepEqual(overview.compare(31, 35, false), { percent: -11, direction: "down", good: true });
    assert.deepEqual(overview.compare(5, 0, true), { percent: null, direction: "up", good: true });
    assert.equal(overview.compare(null, 35, false), null);
    assert.deepEqual(overview.compare(3, 3, true), { percent: 0, direction: "flat", good: null });
  });

  it("lists problems worst first, and only those the person may open", () => {
    const all = overview.problems(summary(), dashboard.attention, 1, null, null);
    assert.equal(all[0]?.id, "late");
    assert.ok(all.findIndex((p) => p.count === 0) > all.findIndex((p) => p.id === "network"), "waiting items come before the clear ones");

    const dispatcher = overview.problems(summary(), dashboard.attention, 1, null, ["admin.delivery.view"]);
    assert.ok(dispatcher.every((p) => (Array.isArray(p.needs) ? p.needs : [p.needs]).includes("admin.delivery.view")));
    assert.ok(!dispatcher.some((p) => p.id === "network"));
  });

  it("puts live restaurants without a commission among the worst problems, for finance (QA S2)", () => {
    const base = summary();
    const withGap = { ...base, queues: { ...base.queues, restaurants_without_commission: 3 } };
    const list = overview.problems(withGap, dashboard.attention, 0, null, ["admin.finance.manage"]);
    const gap = list.find((p) => p.id === "noCommission");
    assert.equal(gap?.count, 3);
    assert.equal(gap?.tone, "bad");
    assert.equal(gap?.href, "/finance#commission");
    assert.equal(list[0]?.id, "noCommission");
    assert.ok(!overview.problems(withGap, dashboard.attention, 0, null, ["admin.delivery.view"]).some((p) => p.id === "noCommission"));
  });

  it("counts a production till connection as failing when deliveries were given up on", () => {
    const base = { environment: "production", status: "active", health: { dead: 0, address_switched_off: false } };
    assert.equal(overview.posFailing(base as never), false);
    assert.equal(overview.posFailing({ ...base, health: { dead: 2, address_switched_off: false } } as never), true);
    assert.equal(overview.posFailing({ ...base, environment: "sandbox", health: { dead: 2, address_switched_off: false } } as never), false);
  });

  it("shows the figures, orders by hour, the late orders and what needs action, each linking to its page", async () => {
    apiAnswers(overviewApi(["admin.dashboard.view", "admin.delivery.view", "admin.order.view", "admin.network.manage", "admin.partner.manage", "admin.promotion.manage"], [
      { environment: "production", status: "active", health: { dead: 3, address_switched_off: false } },
    ]));
    view = await render(await OverviewPage({} as never));

    assert.ok(apiCalls.some((c) => c.path.startsWith("/admin/dashboard/summary?day=today")));
    assert.match(view.text(), /Orders today/);
    assert.match(view.text(), /▲ 20% vs last Wednesday/);
    assert.match(view.text(), /31 min/);
    assert.match(view.text(), /Orders by hour/);
    assert.ok(view.get('a[href="/deliveries/d-late"]'));
    assert.ok(view.get('[data-testid="problems"] a[href="/live-map?late=1"]'));
    assert.ok(view.get('[data-testid="problems"] a[href="/integrations"]'), "a failing till connection is listed");
    assert.ok(view.get('[data-testid="problems"] a[href="/offers"]'));
    assert.ok(view.get('[data-testid="problems"] a[href="/network"]'));
    // Not allowed to open the drivers pages: no driver verification item.
    assert.equal(view.container.querySelector('[data-testid="problems"] a[href="/drivers?kyc_status=pending"]'), null);
  });

  it("does not ask for till connections without the permission to see them", async () => {
    apiAnswers(overviewApi(["admin.dashboard.view"]));
    view = await render(await OverviewPage({} as never));
    assert.ok(!apiCalls.some((c) => c.path === "/admin/integrations"));
  });

  it("says the overview failed rather than showing zeros", async () => {
    apiAnswers((call) => (call.path.startsWith("/admin/dashboard/summary") ? { status: 500, body: { error: { code: "SERVER_ERROR", message: "Down" } } } : overviewApi(["admin.dashboard.view"])(call)));
    view = await render(await OverviewPage({} as never));
    assert.ok(view.get('[role="alert"]'));
    assert.doesNotMatch(view.text(), /Orders today/);
  });
});

describe("shared page parts", () => {
  it("a page header shows the title, a description and the actions; where you are is in the top bar", async () => {
    view = await render(
      await ui.PageHeader({ title: "TL-1", description: "One order", breadcrumbs: [{ label: "Orders", href: "/orders" }], actions: <button type="button">Do</button> }),
    );
    assert.equal(view.get("h1").textContent, "TL-1");
    // The breadcrumb moved to the top bar (portal redesign): none in the header.
    assert.equal(view.container.querySelector("nav"), null);
    assert.match(view.text(), /One order/);
  });

  it("a filter bar is a plain address-bar form with a way to clear it", async () => {
    view = await render(await ui.FilterBar({ action: "/orders", active: true, children: <input name="q" /> }));
    const f = view.get('form[role="search"]');
    assert.equal(f.getAttribute("method"), "get");
    assert.ok(view.get('a[href="/orders"]'));
  });

  it("tabs show one panel at a time, keep the open tab in the address and move with the arrow keys", async () => {
    view = await render(
      <Tabs
        label="Parts"
        items={[
          { id: "one", label: "One", content: <p>First panel</p> },
          { id: "two", label: "Two", count: 3, content: <p>Second panel</p> },
        ]}
      />,
    );
    const panels = view.container.querySelectorAll('[role="tabpanel"]');
    assert.equal((panels[0] as HTMLElement).hidden, false);
    assert.equal((panels[1] as HTMLElement).hidden, true);

    await click(view.byText("Two", '[role="tab"]'));
    assert.equal((panels[1] as HTMLElement).hidden, false);
    assert.equal(window.location.hash, "#two");
    assert.equal(view.byText("Two", '[role="tab"]').getAttribute("aria-selected"), "true");
  });

  it("the hour chart can be read as a table and never uses orange", async () => {
    view = await render(
      charts.HourlyBars({
        today: [{ hour: 9, orders: 2 }],
        compare: [{ hour: 9, orders: 1 }, { hour: 10, orders: 4 }],
        labels: { today: "Today", compare: "Last Wednesday", empty: "None", table: "Show as a table", hour: "Hour", hourLabel: (h) => `${h}:00` },
      }),
    );
    assert.ok(view.get("details table"));
    assert.match(view.get("details table").textContent ?? "", /9:00.*2.*1/);
    assert.equal(view.container.querySelector(".fill-brand, .bg-brand"), null);
  });
});

describe("dark mode", () => {
  it("is light unless dark or the computer's setting was chosen", () => {
    assert.equal(theme.readChoice(null), "light");
    assert.equal(theme.readChoice("dark"), "dark");
    assert.equal(theme.readChoice("system"), "system");
    assert.equal(theme.readChoice("purple"), "light");
    assert.equal(theme.resolveTheme("system", true), "dark");
    assert.equal(theme.resolveTheme("system", false), "light");
    assert.equal(theme.resolveTheme("light", true), "light");
  });

  it("sets the theme before the page is drawn", () => {
    assert.match(theme.THEME_SCRIPT, /prefers-color-scheme: dark/);
    assert.match(theme.THEME_SCRIPT, /data-theme/);
    assert.match(theme.THEME_SCRIPT, /tastylife\.theme/);
  });
});

describe("restaurant offers waiting for approval", () => {
  const offer = {
    id: OFFER, name: "Lunch deal", restaurant: { id: RESTAURANT, name: "Burger Lab" }, branch: null,
    state: "scheduled", state_label: "Scheduled", review_status: "pending", review_note: null, live_now: false,
    starts_at: "2026-12-10T10:00:00+01:00", ends_at: null, uses_count: 0,
    customer_text: { headline: "20% off the whole menu", conditions: ["From 10 000 FC"] }, created_at: null,
  };

  it("lists waiting offers as customers would read them, with the approval switch", async () => {
    apiAnswers((call) => {
      if (call.path.startsWith("/admin/offers/settings")) return { body: { data: { require_approval: true } } };
      if (call.path.startsWith("/admin/offers")) return page([offer]);
      return { body: { data: null } };
    });
    view = await render(await OffersPage({ searchParams: Promise.resolve({}) }));

    assert.ok(apiCalls.some((c) => c.path === "/admin/offers?page=1&review=pending"));
    assert.match(view.text(), /20% off the whole menu/);
    assert.match(view.text(), /From 10 000 FC/);
    assert.match(view.text(), /Approval required/);
    assert.ok(view.get(`input[name="offer"][value="${OFFER}"]`));
    assert.ok(view.get('input[name="require_approval"][value="0"]'), "the switch turns approval off");
  });

  it("approves, and refuses a rejection without a reason", async () => {
    apiAnswers(() => ({ body: { data: { id: OFFER, review_status: "approved" } } }));
    const ok = await actions.reviewOffer(null, form({ offer: OFFER, decision: "approve" }));
    assert.equal(ok.ok, true);
    const call = apiCalls.find((c) => c.path === `/admin/offers/${OFFER}/review`);
    assert.deepEqual(call?.body, { decision: "approve", note: null });
    assert.ok(call && (call.headers["idempotency-key"] ?? call.headers["Idempotency-Key"]), "protected against a double click");
    assert.ok(revalidated.includes("/offers"));

    const refused = await actions.reviewOffer(null, form({ offer: OFFER, decision: "reject", note: "" }));
    assert.equal(refused.ok, false);
  });

  it("changes whether new offers wait for approval", async () => {
    apiAnswers(() => ({ body: { data: { require_approval: false } } }));
    await actions.setOfferApproval(null, form({ require_approval: "0" }));
    assert.deepEqual(apiCalls.find((c) => c.path === "/admin/offers/settings")?.body, { require_approval: false });
  });
});

describe("reported reviews", () => {
  const review = {
    id: RATING, order_reference: "TL-9", restaurant: "Burger Lab", driver: null, restaurant_score: 1, driver_score: null,
    comment: "Awful people", status: "published", moderation_code: null, moderated_by: null, created_at: "2026-12-08T10:00:00+00:00",
    reply: null, reported_at: "2026-12-09T08:00:00+00:00", report_reason: "abusive", report_note: "Insults our staff",
  };

  it("shows each reported review with why it was reported, and hide or keep", async () => {
    apiAnswers(() => page([review]));
    view = await render(await ReviewsPage({ searchParams: Promise.resolve({}) }));
    assert.ok(apiCalls.some((c) => c.path === "/admin/ratings?reported=1&page=1"));
    assert.match(view.text(), /Awful people/);
    assert.match(view.text(), /Insults our staff/);
    assert.ok(view.get('input[name="decision"][value="hide"]'));
    assert.ok(view.get('input[name="decision"][value="keep"]'));
  });

  it("hides with a reason code, or keeps it published", async () => {
    apiAnswers(() => ({ body: { data: {} } }));
    await actions.decideReportedReview(null, form({ rating: RATING, decision: "hide", moderation_code: "abusive" }));
    await actions.decideReportedReview(null, form({ rating: RATING, decision: "keep" }));
    const calls = apiCalls.filter((c) => c.path === `/admin/ratings/${RATING}/moderation`);
    assert.deepEqual(calls.map((c) => c.body), [
      { status: "hidden", moderation_code: "abusive" },
      { status: "published", moderation_code: null },
    ]);
    assert.ok(revalidated.includes("/reviews"));
  });

  it("says when nothing is waiting", async () => {
    apiAnswers(() => page([]));
    view = await render(await ReviewsPage({ searchParams: Promise.resolve({}) }));
    assert.match(view.text(), /No reported review is waiting/);
  });
});

describe("a branch accepting orders by itself", () => {
  it("shows who decided and lets TastyLife decide instead", async () => {
    apiAnswers((call) => {
      if (call.path === `/admin/restaurants/${RESTAURANT}`) {
        return {
          body: {
            data: {
              id: RESTAURANT, name: "Burger Lab", slug: "burger-lab", status: "active", status_reason: null, is_orderable: true, branch_count: 1,
              allowed_statuses: ["suspended"],
              branches: [{ id: BRANCH, name: "Gombe", address: null, status: "open", h3_cell: null, timezone: null, is_open: true, next_opening_at: null,
                auto_accept: { enabled: true, owner_choice: false, override: "on", note: "Misses orders at night" } }],
              members: [],
            },
          },
        };
      }
      return { status: 404, body: { error: { code: "NOT_FOUND", message: "No" } } };
    });
    view = await render(await RestaurantPage({ params: Promise.resolve({ restaurant: RESTAURANT }) }));

    const panel = view.get('[data-testid="auto-accept"]');
    assert.match(panel.textContent ?? "", /Decided by TastyLife/);
    assert.match(panel.textContent ?? "", /Misses orders at night/);
    assert.equal((view.get(`[data-testid="auto-accept"] select[name="override"]`) as HTMLSelectElement).value, "on");
  });

  it("sends on, off, or back to the restaurant's choice", async () => {
    apiAnswers(() => ({ body: { data: {} } }));
    await actions.setBranchAutoAccept(null, form({ branch: BRANCH, restaurant: RESTAURANT, override: "owner", note: "ignored" }));
    await actions.setBranchAutoAccept(null, form({ branch: BRANCH, restaurant: RESTAURANT, override: "off", note: "Too many refusals" }));
    const calls = apiCalls.filter((c) => c.path === `/admin/branches/${BRANCH}/auto-accept`);
    assert.deepEqual(calls.map((c) => [c.method, c.body]), [
      ["PUT", { override: null, note: "ignored" }],
      ["PUT", { override: "off", note: "Too many refusals" }],
    ]);
    assert.ok(revalidated.includes(`/restaurants/${RESTAURANT}`));
  });
});

describe("delivery zones in a marketing segment", () => {
  it("turns ticked zones into the segment's zone rule", async () => {
    const rules = await advanced.rulesFromForm(form({ name: "Gombe", zone_ids: [ZONE, "not-a-zone"] }));
    assert.deepEqual(rules.zone_ids, [ZONE]);
  });
});
