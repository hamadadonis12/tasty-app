/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, resetNext, revalidated, type ApiCall } from "./support/next.ts";
import { click, render, settle, type Rendered } from "./support/dom.tsx";

/**
 * The restaurant portal's advanced pages: offers, reviews, the menu table
 * and the richer sales report, with their actions and the rules behind them.
 */
let offerForm: typeof import("../src/lib/offer-form.ts");
let menuTable: typeof import("../src/lib/menu-table.ts");
let photo: typeof import("../src/lib/photo-resize.ts");
let reviews: typeof import("../src/components/reviews.tsx");
let extras: typeof import("../src/components/report-extras.tsx");
let actions: typeof import("../src/lib/portal-actions.ts");
let OffersPage: typeof import("../src/app/(portal)/offers/page.tsx").default;
let ReviewsPage: typeof import("../src/app/(portal)/reviews/page.tsx").default;
let MenuTablePage: typeof import("../src/app/(portal)/menu-table/page.tsx").default;
let ReportsPage: typeof import("../src/app/(portal)/reports/page.tsx").default;

before(async () => {
  offerForm = await import("../src/lib/offer-form.ts");
  menuTable = await import("../src/lib/menu-table.ts");
  photo = await import("../src/lib/photo-resize.ts");
  reviews = await import("../src/components/reviews.tsx");
  extras = await import("../src/components/report-extras.tsx");
  actions = await import("../src/lib/portal-actions.ts");
  OffersPage = (await import("../src/app/(portal)/offers/page.tsx")).default;
  ReviewsPage = (await import("../src/app/(portal)/reviews/page.tsx")).default;
  MenuTablePage = (await import("../src/app/(portal)/menu-table/page.tsx")).default;
  ReportsPage = (await import("../src/app/(portal)/reports/page.tsx")).default;
});

const RESTAURANT = "11111111-1111-1111-1111-111111111111";
const BRANCH = "22222222-2222-2222-2222-222222222222";
const DISH = "33333333-3333-3333-3333-333333333333";
const FRIES = "44444444-4444-4444-4444-444444444444";
const BURGERS = "55555555-5555-5555-5555-555555555555";
const SIDES = "66666666-6666-6666-6666-666666666666";
const OFFER = "77777777-7777-7777-7777-777777777777";
const REVIEW = "88888888-8888-8888-8888-888888888888";

let view: Rendered | null = null;

beforeEach(() => {
  resetNext();
  cookieJar.set("tastylife_owner_session", { value: "tok-1" });
  cookieJar.set("tastylife_lang", { value: "en" });
  cookieJar.set("tastylife_owner_branch", { value: BRANCH });
});

afterEach(async () => {
  await view?.unmount();
  view = null;
});

const restaurants = [{ id: RESTAURANT, name: "Burger Lab", status: "active", branches: [{ id: BRANCH, name: "Gombe" }] }];

const menu = {
  branch: { id: BRANCH, name: "Gombe", currency: "CDF" },
  categories: [
    { id: BURGERS, name: "Burgers", items: [{ id: DISH, name: "Lab Classic", price_centimes: 850000, availability: "available", image_url: null, image_variants: { thumb: "https://img/thumb.jpg", medium: null } }] },
    { id: SIDES, name: "Sides", items: [{ id: FRIES, name: "Fries", price_centimes: 300050, availability: "hidden", image_url: null }] },
  ],
};

function offer(overrides: Record<string, unknown> = {}) {
  return {
    id: OFFER, name: "Lunch week", kind: "percent", percent_bps: 1500, amount_minor: 0, max_discount_minor: 300000,
    buy_quantity: 0, get_quantity: 0, currency: "CDF", scope: "categories", targets: [{ id: BURGERS, name: "Burgers" }],
    branch: null, min_subtotal_minor: 1000000, schedule: [{ days: [1, 2, 3], from: "12:00", to: "14:00" }],
    starts_at: "2026-12-05T18:00:00+02:00", ends_at: null, max_uses_total: 100, max_uses_per_customer: 2, uses_count: 7,
    state: "active", state_label: "Active", review_status: "approved", review_note: null, live_now: true,
    customer_text: { headline: "15% off Burgers", conditions: ["On orders of 10 000 FC or more", "Mon–Wed 12:00–14:00"] },
    created_at: null,
    ...overrides,
  };
}

function answer(routes: Record<string, { data: unknown; meta?: Record<string, unknown> }>, permissions?: string[]): void {
  apiAnswers((call: ApiCall) => {
    if (call.path === "/owner/restaurants") return { body: { data: restaurants } };
    if (call.path === "/auth/me") return permissions ? { body: { data: { user: { permissions } } } } : { status: 500, body: {} };
    for (const [prefix, body] of Object.entries(routes)) {
      if (call.path.startsWith(prefix)) return { body: { data: body.data, meta: body.meta ?? {} } };
    }
    return { body: { data: null } };
  });
}

describe("the offer form's rules", () => {
  it("sends amounts in centimes, percentages in hundredths, and only what the kind needs", () => {
    const base = { ...offerForm.EMPTY_FIELDS, name: " Lunch ", percent: "12,5", maxDiscount: "3000", minimum: "10000", happyHours: true, days: [3, 1], from: "12:00", to: "14:00" };
    const draft = offerForm.draftFrom(base);
    assert.equal(draft.name, "Lunch");
    assert.equal(draft.percent_bps, 1250);
    assert.equal(draft.max_discount_minor, 300000);
    assert.equal(draft.min_subtotal_minor, 1000000);
    assert.deepEqual(draft.schedule, [{ days: [1, 3], from: "12:00", to: "14:00" }]);
    assert.equal("amount_minor" in draft, false);

    const delivery = offerForm.draftFrom({ ...base, kind: "free_delivery", scope: "items", targets: [DISH] });
    assert.equal(delivery.scope, "menu");
    assert.deepEqual(delivery.target_ids, []);
    assert.equal("percent_bps" in delivery, false);

    const bogo = offerForm.draftFrom({ ...base, kind: "buy_x_get_y", buy: "2", get: "1", happyHours: false });
    assert.equal(bogo.buy_quantity, 2);
    assert.equal(bogo.schedule, null);
    assert.equal(offerForm.toBasisPoints("abc"), null);
  });

  it("turns a saved offer back into the form, dates on the branch clock", () => {
    const fields = offerForm.fieldsFrom(offer() as never);
    assert.equal(fields.percent, "15");
    assert.equal(fields.maxDiscount, "3000");
    assert.equal(fields.startsAt, "2026-12-05T18:00");
    assert.equal(fields.appliesTo, "restaurant");
    assert.deepEqual(fields.targets, [BURGERS]);
    assert.deepEqual(offerForm.offerActions({ state: "active" }), ["paused", "stopped"]);
    assert.deepEqual(offerForm.offerActions({ state: "expired" }), []);
  });
});

describe("the offers page", () => {
  it("lists offers with their state, customer text and use counts, and offers a form with a preview", async () => {
    answer({
      [`/owner/branches/${BRANCH}/offers`]: { data: [offer(), offer({ id: "o-2", name: "Old", state: "stopped", live_now: false, review_status: "rejected", review_note: "Too generous" })], meta: { require_approval: true, whole_restaurant_allowed: true } },
      [`/owner/branches/${BRANCH}/menu`]: { data: menu },
    });

    view = await render(await OffersPage());
    const text = view.text();
    assert.match(text, /^Offers/);
    assert.match(text, /15% off Burgers/);
    assert.match(text, /Used 7 of 100 times/);
    assert.match(text, /Every branch/);
    assert.match(text, /Refused by TastyLife/);
    assert.match(text, /Why: Too generous/);
    // The new-offer form opens in a side panel from the page header.
    await click(view.byText("+ New offer", "button") as HTMLButtonElement);
    assert.match(view.text(), /TastyLife checks new offers/);
    assert.ok(view.byText("Pause", "button"));
    // TastyLife checks offers here, so the button says where it goes (agreed design).
    assert.ok(view.byText("Send to TastyLife", "button"));
  });

  it("is refused to staff who do not manage the menu", async () => {
    answer({}, ["owner.order.view"]);
    view = await render(await OffersPage());
    assert.match(view.text(), /Only someone who manages the menu/);
  });

  it("shows the API's reason when an offer is refused", async () => {
    apiAnswers(() => apiError(422, "VALIDATION_FAILED", "Invalid", { amount_minor: ["The amount off cannot be more than the minimum order."] }));
    const result = await actions.saveOffer(BRANCH, offerForm.draftFrom({ ...offerForm.EMPTY_FIELDS, name: "x", kind: "fixed", amount: "5" }));
    assert.equal(result.message, "The amount off cannot be more than the minimum order.");
  });
});

describe("reviews", () => {
  it("checks a public reply as the API does", () => {
    assert.equal(reviews.replyProblem("Thank you, see you soon!", 600), null);
    assert.equal(reviews.replyProblem("Call +243 81 234 5678", 600), "reviews.problem.phone");
    assert.equal(reviews.replyProblem("chef@example.com", 600), "reviews.problem.email");
    assert.equal(reviews.replyProblem("see www.example.com", 600), "reviews.problem.link");
    assert.equal(reviews.replyProblem("x", 600), "reviews.problem.short");
    assert.equal(reviews.replyProblem("a".repeat(601), 600), "reviews.problem.long");
  });

  const list = {
    data: [
      { id: REVIEW, order_reference: "TL-1", branch: "Gombe", score: 1, comment: "Cold food", created_at: "2026-12-02T10:00:00+00:00", reply: null, replied_at: null, reported: false, report_reason: null },
      { id: "r-2", order_reference: "TL-2", branch: "Gombe", score: 5, comment: "Great", created_at: "2026-12-01T10:00:00+00:00", reply: "Thank you!", replied_at: null, reported: true, report_reason: "spam" },
    ],
    meta: { summary: { average: 3, count: 2, unanswered: 1, by_score: { "1": 1, "2": 0, "3": 0, "4": 0, "5": 1 } }, report_reasons: [], reply_max_length: 600, read_only: false, total: 2 },
  };

  it("lists reviews with the summary, replies and reports, and answer buttons", async () => {
    answer({ [`/owner/branches/${BRANCH}/reviews`]: list });
    view = await render(await ReviewsPage({ searchParams: Promise.resolve({ filter: "unanswered" }) }));
    const text = view.text();
    assert.match(text, /3\.0\s?★/);
    assert.match(text, /Cold food/);
    assert.match(text, /Your public reply/);
    assert.match(text, /Thank you!/);
    assert.match(text, /Reported to TastyLife/);
    assert.ok(apiCalls.some((c) => c.path.includes("filter=unanswered")));
    // A review waiting for an answer opens with its reply box (agreed design).
    assert.ok(view.get("textarea"));
    assert.ok(view.byText("Post reply", "button"));
  });

  it("keeps Publish off while the reply has a phone number", async () => {
    view = await render(<reviews.ReviewActions branchId={BRANCH} review={list.data[0] as never} maxLength={600} />);
    const area = view.get("textarea") as HTMLTextAreaElement;
    const setter = Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype, "value")!.set!;
    setter.call(area, "Call 0812345678");
    area.dispatchEvent(new Event("input", { bubbles: true }));
    await settle();
    assert.match(view.text(), /cannot contain a phone number/);
    assert.equal((view.byText("Post reply", "button") as HTMLButtonElement).disabled, true);
  });

  it("reports a review with its reason and note", async () => {
    answer({});
    const result = await actions.reportReview(BRANCH, REVIEW, "abusive", " Insults the cook ");
    assert.equal(result.ok, true);
    const call = apiCalls.find((c) => c.method === "POST")!;
    assert.equal(call.path, `/owner/branches/${BRANCH}/reviews/${REVIEW}/report`);
    assert.deepEqual(call.body, { reason: "abusive", note: "Insults the cook" });
  });
});

describe("the menu table", () => {
  it("sends only what changed, and a bad price so the API names its row", () => {
    const rows = menuTable.rowsFrom(menu.categories as never);
    assert.equal(rows[0]!.imageUrl, "https://img/thumb.jpg");
    assert.equal(rows[1]!.price, "3 000.50");

    const edited = rows.map((r) => (r.id === DISH ? { ...r, price: "9000" } : { ...r, price: "abc", categoryId: BURGERS }));
    assert.deepEqual(menuTable.editsBetween(rows, edited), [
      { id: DISH, price_centimes: 900000 },
      { id: FRIES, price_centimes: -1, category_id: BURGERS },
    ]);
    assert.deepEqual(menuTable.editsBetween(rows, rows), []);
  });

  it("changes the selected dishes together", () => {
    const rows = menuTable.rowsFrom(menu.categories as never);
    const raised = menuTable.applyToSelected(rows, new Set([DISH]), { pricePercent: 10, availability: "hidden" });
    assert.equal(raised[0]!.price, "9 350");
    assert.equal(raised[0]!.availability, "hidden");
    assert.equal(raised[1]!.price, rows[1]!.price);
  });

  it("makes photos smaller before sending, never larger", () => {
    assert.deepEqual(photo.fitWithin(4000, 3000), { width: 1600, height: 1200 });
    assert.deepEqual(photo.fitWithin(800, 600), { width: 800, height: 600 });
  });

  it("renders every dish in one table, and staff see prices they cannot change", async () => {
    answer({ [`/owner/branches/${BRANCH}/menu`]: { data: menu } }, ["owner.inventory.manage"]);
    view = await render(await MenuTablePage());
    assert.match(view.text(), /Quick edit table/);
    assert.match(view.text(), /You can change availability here/);
    const price = view.get(`input[aria-label="Price of Lab Classic"]`) as HTMLInputElement;
    assert.equal(price.value, "8 500");
    assert.equal(price.disabled, true);
    // No spreadsheet import for staff.
    assert.doesNotMatch(view.text(), /Download the menu/);
  });

  it("brings back the API's row-by-row check when nothing was saved", async () => {
    apiAnswers(() =>
      apiError(422, "VALIDATION_FAILED", "Nothing was saved", {
        rows: [{ row: 2, id: FRIES, name: "Fries", action: "error", changes: {}, errors: ["Enter a price between 0 and 1 000 000."] }],
        summary: { update: 1, create: 0, unchanged: 0, problems: 1 },
      }),
    );
    const result = await actions.saveMenuTable(BRANCH, [{ id: FRIES, price_centimes: -1 }], false, "k");
    assert.equal(result.ok, false);
    assert.equal(result.result?.summary.problems, 1);
    assert.equal(result.result?.rows[0]?.errors[0], "Enter a price between 0 and 1 000 000.");
  });

  it("imports a spreadsheet only after a check, and refuses an empty choice", async () => {
    const empty = await actions.importMenu(BRANCH, new FormData(), true);
    assert.equal(empty.ok, false);

    answer({ [`/owner/branches/${BRANCH}/menu/import`]: { data: { dry_run: true, valid: true, saved: 0, summary: { update: 1, create: 0, unchanged: 3, problems: 0 }, rows: [] } } });
    const data = new FormData();
    data.append("file", new File(["id,category\n"], "menu.csv", { type: "text/csv" }));
    const checked = await actions.importMenu(BRANCH, data, true, "k2");
    assert.equal(checked.result?.valid, true);
    assert.deepEqual(revalidated, []);
  });
});

describe("the sales report", () => {
  it("says how a figure moved, with cancellations going up shown as worse", () => {
    assert.deepEqual(extras.change(120, 100), { text: "+20 %", tone: "up" });
    assert.deepEqual(extras.change(90, 100), { text: "−10 %", tone: "down" });
    assert.deepEqual(extras.change(5, 0), { text: "new", tone: "up" });
    assert.equal(extras.change(0, 0), null);
  });

  it("shows the comparison, best dishes, busy hours, stars per week and a download link", async () => {
    const headline = { orders_placed: 10, orders_delivered: 8, orders_cancelled: 2, revenue_centimes: 8000000, average_order_centimes: 1000000, average_rating: 4.5, ratings: 4 };
    answer({
      [`/owner/branches/${BRANCH}/reports`]: {
        data: {
          scope: BRANCH, read_only: false, from: "2026-12-01T00:00:00+01:00", to: "2026-12-07T23:59:59+01:00", currency: "CDF",
          orders_placed: 10, orders_delivered: 8, orders_cancelled: 2, revenue_centimes: 8000000, revenue_by_currency: {}, average_order_centimes: 1000000,
          by_branch: [], cancellations: [{ reason: "Too busy", count: 2 }], daily: [], top_items: [],
          best_dishes: [{ name: "Lab Classic", quantity: 12, revenue_centimes: 10200000, currency: "CDF" }],
          busy_hours: [{ day: 3, hour: 12, orders: 5 }],
          ratings_trend: [{ week_of: "2026-11-30", ratings: 4, average: 4.5 }],
          current: headline,
          previous: { ...headline, orders_delivered: 4, orders_cancelled: 1, from: "2026-11-24T00:00:00+01:00", to: "2026-11-30T23:59:59+01:00" },
        },
      },
    });

    view = await render(await ReportsPage({ searchParams: Promise.resolve({ from: "2026-12-01", to: "2026-12-07" }) }));
    const text = view.text();
    assert.match(text, /compared with 24\/11\/2026/);
    assert.match(text, /▲ 100 %/);
    assert.match(text, /Lab Classic/);
    // The dishes table: name, then how many sold.
    assert.match(text, /Lab Classic12/);
    assert.ok(view.get('td[aria-label="Wed 12:00: 5 orders"]'));
    assert.match(text, /4\.5 ★/);
    const link = view.byText("Download (CSV)", "a") as HTMLAnchorElement;
    assert.equal(link.getAttribute("href"), `/downloads/report?branch=${BRANCH}&from=2026-12-01&to=2026-12-07`);
  });

  it("keeps the dates form, with the reason beside the dates, when the period is backwards (S10)", async () => {
    apiAnswers((call: ApiCall) => {
      if (call.path === "/owner/restaurants") return { body: { data: restaurants } };
      if (call.path.includes("/reports")) {
        return apiError(422, "VALIDATION_FAILED", "Please check the highlighted fields.", { to: ["The end date must be on or after the start date."] });
      }
      return { body: { data: null } };
    });

    view = await render(await ReportsPage({ searchParams: Promise.resolve({ from: "2026-12-07", to: "2026-12-01" }) }));

    assert.equal((view.get('input[name="from"]') as HTMLInputElement).value, "2026-12-07");
    assert.equal((view.get('input[name="to"]') as HTMLInputElement).value, "2026-12-01");
    assert.match(view.get("#report-to-error").textContent ?? "", /on or after the start date/);
    assert.equal(view.container.querySelector('a[href^="/downloads/report"]'), null, "no download for a refused period");
  });
});
