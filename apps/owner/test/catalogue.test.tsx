/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, resetNext, revalidated, type ApiCall } from "./support/next.ts";
import { click, render, settle, submit, type, type Rendered } from "./support/dom.tsx";

/**
 * The listing, menu extras and payments pages and their actions (G-111,
 * G-125, G-110, G-123), rendered from what the API answers.
 */
let ListingPage: typeof import("../src/app/(portal)/listing/page.tsx").default;
let ExtrasPage: typeof import("../src/app/(portal)/menu-extras/page.tsx").default;
let MoneyPage: typeof import("../src/app/(portal)/money/page.tsx").default;
let actions: typeof import("../src/lib/catalogue-actions.ts");

before(async () => {
  ListingPage = (await import("../src/app/(portal)/listing/page.tsx")).default;
  ExtrasPage = (await import("../src/app/(portal)/menu-extras/page.tsx")).default;
  MoneyPage = (await import("../src/app/(portal)/money/page.tsx")).default;
  actions = await import("../src/lib/catalogue-actions.ts");
});

const RESTAURANT = "11111111-1111-1111-1111-111111111111";
const BRANCH = "22222222-2222-2222-2222-222222222222";
const DISH = "33333333-3333-3333-3333-333333333333";
const FRIES = "44444444-4444-4444-4444-444444444444";

let view: Rendered | null = null;

beforeEach(() => {
  resetNext();
  cookieJar.set("tastylife_owner_session", { value: "tok-1" });
  cookieJar.set("tastylife_lang", { value: "en" });
});

afterEach(async () => {
  await view?.unmount();
  view = null;
});

const restaurants = [{ id: RESTAURANT, name: "Burger Lab", status: "active", branches: [{ id: BRANCH, name: "Gombe" }] }];

function answer(routes: Record<string, unknown>): void {
  apiAnswers((call: ApiCall) => {
    if (call.path === "/owner/restaurants") return { body: { data: restaurants } };
    for (const [prefix, data] of Object.entries(routes)) {
      if (call.path.startsWith(prefix)) return { body: { data, meta: {} } };
    }
    return { body: { data: null } };
  });
}

const form = (fields: Record<string, string | string[]>): FormData => {
  const data = new FormData();
  for (const [k, v] of Object.entries(fields)) for (const one of [v].flat()) data.append(k, one);
  return data;
};

describe("the listing (G-111)", () => {
  it("shows the cuisines and tags to choose from, the districts, and reviews with an honest average", async () => {
    answer({
      [`/owner/restaurants/${RESTAURANT}/profile`]: {
        id: RESTAURANT, city: { name: "Kinshasa", currency: "CDF" }, currency: "CDF", limits: { cuisines: 3, tags: 6 },
        cuisines: [{ code: "grill", name: "Grill", selected: true }, { code: "pizza", name: "Pizza", selected: false }],
        tags: [{ code: "late-night", name: "Late night", selected: false }],
        districts: [{ id: "d-1", name: "Gombe" }],
        branches: [{ id: BRANCH, name: "Gombe", district_id: "d-1", currency: "CDF" }],
        rating: { average: null, count: 0 },
      },
      [`/owner/restaurants/${RESTAURANT}/ratings`]: [],
      [`/owner/restaurants/${RESTAURANT}/images`]: pictures(),
    });

    view = await render(await ListingPage());

    assert.match(view.text(), /Cuisines \(up to 3\)/);
    assert.equal((view.get('input[value="grill"]') as HTMLInputElement).checked, true);
    assert.equal((view.get('input[value="pizza"]') as HTMLInputElement).checked, false);
    assert.match(view.text(), /No ratings yet/);
    assert.doesNotMatch(view.text(), /undefined|NaN/);
  });

  it("saves the ticked codes", async () => {
    const result = await actions.saveListing(null, form({ restaurant: RESTAURANT, cuisines: ["grill", "pizza"], tags: [] }));

    assert.equal(result.ok, true);
    assert.equal(apiCalls[0].method, "PUT");
    assert.deepEqual(apiCalls[0].body, { cuisines: ["grill", "pizza"], tags: [] });
    assert.ok(revalidated.includes("/listing"));
  });

  it("saves how the app shows the restaurant while closed or busy, and refuses anything else", async () => {
    const result = await actions.saveStatusLook(null, form({ restaurant: RESTAURANT, closed: "greyed", busy: "badge" }));

    assert.equal(result.ok, true);
    assert.equal(apiCalls[0].method, "PUT");
    assert.match(apiCalls[0].path, /\/status-look$/);
    assert.deepEqual(apiCalls[0].body, { closed: "greyed", busy: "badge" });

    const refused = await actions.saveStatusLook(null, form({ restaurant: RESTAURANT, closed: "hidden", busy: "badge" }));
    assert.equal(refused.ok, false);
    assert.equal(apiCalls.length, 1);
  });

  it("saves the whole listing page with one button: codes, the closed and busy look, and each branch's district", async () => {
    const B1 = "7d1f0c2e-5b7a-4c1e-9a55-0c9f7a1b2c3d";
    const D1 = "8e2a1d3f-6c8b-4d2f-8b66-1d0a8b2c3d4e";
    const result = await actions.saveListingPage(
      null,
      form({ restaurant: RESTAURANT, cuisines: ["grill"], tags: [], closed: "greyed", busy: "badge", branch: [B1], [`district_${B1}`]: D1 }),
    );

    assert.equal(result.ok, true);
    assert.deepEqual(apiCalls.map((c) => c.path.replace(/^.*\/(profile|status-look|district)$/, "$1")), ["profile", "status-look", "district"]);
    assert.deepEqual(apiCalls[2].body, { district_id: D1 });
  });
});

function pictures(overrides: Record<string, unknown> = {}) {
  const shape = (ratio: number, w: number, h: number) => ({ ratio, min_width: w, min_height: h, widths: [1200, 600] });
  return {
    id: RESTAURANT, cover_url: null, cover_sizes: [], logo_url: null, logo_sizes: [],
    branches: [{ id: BRANCH, name: "Gombe", cover_url: null, cover_sizes: [] }],
    limits: { cover: shape(16 / 9, 800, 450), logo: shape(1, 160, 160), max_kilobytes: 5120 },
    ...overrides,
  };
}

const listingRoutes = (images: Record<string, unknown>) => ({
  [`/owner/restaurants/${RESTAURANT}/profile`]: {
    id: RESTAURANT, city: { name: "Kinshasa", currency: "CDF" }, currency: "CDF", limits: { cuisines: 3, tags: 6 },
    cuisines: [], tags: [], districts: [], branches: [], rating: { average: null, count: 0 },
  },
  [`/owner/restaurants/${RESTAURANT}/ratings`]: [],
  [`/owner/restaurants/${RESTAURANT}/images`]: images,
});

describe("the preview in the app (owner request)", () => {
  it("draws the restaurant's page from its real dishes and live offers, and shows a change before Save", async () => {
    answer({
      [`/owner/restaurants/${RESTAURANT}/profile`]: {
        id: RESTAURANT, city: { name: "Kinshasa", currency: "CDF" }, currency: "CDF", limits: { cuisines: 3, tags: 6 },
        cuisines: [{ code: "burgers", name: "Burgers", selected: true }, { code: "salads", name: "Salads", selected: false }],
        tags: [], districts: [{ id: "d-1", name: "Gombe" }],
        branches: [{ id: BRANCH, name: "Gombe", district_id: "d-1", currency: "CDF" }],
        rating: { average: 4.6, count: 212 },
      },
      [`/owner/restaurants/${RESTAURANT}/ratings`]: [],
      [`/owner/restaurants/${RESTAURANT}/images`]: pictures(),
      [`/owner/branches/${BRANCH}/menu`]: {
        branch: { id: BRANCH, name: "Gombe", currency: "CDF" },
        categories: [
          { id: "c-1", name: "Burgers", position: 0, serving_times: [], items: [
            { id: DISH, name: "Cheese Burger EK", description: "Double smash patty", effective_price_centimes: 3375000, image_url: null, image_variants: { thumb: null, medium: null }, availability: "available" },
            { id: FRIES, name: "Hidden dish", description: null, effective_price_centimes: 100, image_url: null, image_variants: { thumb: null, medium: null }, availability: "hidden" },
          ] },
          { id: "c-2", name: "Wings", position: 1, serving_times: [], items: [] },
        ],
      },
      [`/owner/branches/${BRANCH}/offers`]: [
        { id: "o-1", live_now: true, customer_text: { headline: "15% off all burgers", conditions: [] } },
        { id: "o-2", live_now: false, customer_text: { headline: "Paused offer", conditions: [] } },
      ],
    });

    view = await render(await ListingPage());
    const phone = view.get('aside[aria-label="Preview in the app"]');

    assert.match(phone.textContent ?? "", /Burger Lab/);
    assert.match(phone.textContent ?? "", /Burgers · Gombe/);
    assert.match(phone.textContent ?? "", /★ 4\.6 \(212\)/);
    assert.match(phone.textContent ?? "", /15% off all burgers/);
    assert.doesNotMatch(phone.textContent ?? "", /Paused offer|Hidden dish|Wings/);
    assert.match(phone.textContent ?? "", /Cheese Burger EK/);
    assert.match(phone.textContent ?? "", /Customers see this now/);
    const withChanges = [...phone.querySelectorAll("button")].find((b) => b.textContent === "With your changes") as HTMLButtonElement;
    assert.equal(withChanges.disabled, true);

    await click(view.get('input[value="salads"]') as HTMLElement);

    assert.equal(withChanges.disabled, false);
    assert.equal(withChanges.getAttribute("aria-pressed"), "true");
    assert.match(phone.textContent ?? "", /Burgers, Salads · Gombe/);
    assert.match(phone.textContent ?? "", /Not saved yet/);

    // Closed and busy, as the restaurant chooses (owner request).
    const stateButton = (label: string) => [...phone.querySelectorAll("button")].find((b) => b.textContent === label) as HTMLButtonElement;
    await click(stateButton("Closed"));
    assert.match(view.get('[data-testid="preview-banner"]').textContent ?? "", /Closed now\. Opens at/);
    await click(view.get('input[name="closed"][value="greyed"]') as HTMLElement);
    assert.equal(view.container.querySelector('[data-testid="preview-banner"]'), null);
    assert.ok(view.get('[data-testid="preview-closed-card"]'));
    await click(view.get('input[name="busy"][value="badge"]') as HTMLElement);
    assert.equal(stateButton("Busy").getAttribute("aria-pressed"), "true");
    assert.match(view.get('[data-testid="preview-busy-badge"]').textContent ?? "", /Busy · \+15 min/);

    const liveNow = [...phone.querySelectorAll("button")].find((b) => b.textContent === "Live now") as HTMLButtonElement;
    await click(liveNow);
    assert.match(phone.textContent ?? "", /Burgers · Gombe/);
    assert.doesNotMatch(phone.textContent ?? "", /Burgers, Salads/);
  });
});

describe("the cover photo and logo (owner request)", () => {
  it("says what customers see without one, and the sizes to use", async () => {
    answer(listingRoutes(pictures()));

    view = await render(await ListingPage());

    assert.match(view.text(), /Cover photo and logo/);
    assert.match(view.text(), /at least 800 × 450 pixels/);
    assert.match(view.text(), /No cover yet: customers see a food photo for your cuisine/);
    assert.match(view.text(), /No logo yet/);
    assert.equal(view.container.querySelectorAll('input[type="file"][name="image"]').length, 2);
    assert.equal(view.container.querySelectorAll("img").length, 0);
    // One branch: no separate branch covers offered.
    assert.doesNotMatch(view.text(), /A different cover for a branch/);
  });

  it("shows the current cover and logo, with Replace and Remove", async () => {
    answer(listingRoutes(pictures({
      cover_url: "https://cdn.example/restaurants/r/cover-1200.jpg",
      logo_url: "https://cdn.example/restaurants/r/logo-512.jpg",
      branches: [
        { id: BRANCH, name: "Gombe", cover_url: null, cover_sizes: [] },
        { id: FRIES, name: "Limete", cover_url: "https://cdn.example/b-1200.jpg", cover_sizes: [] },
      ],
    })));

    view = await render(await ListingPage());

    const images = Array.from(view.container.querySelectorAll("img"));
    assert.deepEqual(images.map((i) => i.getAttribute("src")), [
      "https://cdn.example/restaurants/r/cover-1200.jpg",
      "https://cdn.example/restaurants/r/logo-512.jpg",
      "https://cdn.example/b-1200.jpg",
    ]);
    assert.equal(images[0].getAttribute("alt"), "Cover photo");
    assert.match(view.text(), /Replace/);
    assert.match(view.text(), /Uses the restaurant's cover/);
  });

  it("sends the picture to the API as a form, and refuses a wrong file before sending", async () => {
    const jpeg = new File([new Uint8Array(2048)], "front.jpg", { type: "image/jpeg" });
    const data = form({ restaurant: RESTAURANT, kind: "cover" });
    data.set("image", jpeg);

    const result = await actions.uploadRestaurantPicture(null, data);

    assert.equal(result.ok, true);
    assert.equal(apiCalls[0].method, "POST");
    assert.equal(apiCalls[0].path, `/owner/restaurants/${RESTAURANT}/images/cover`);
    assert.ok(apiCalls[0].body instanceof FormData);
    assert.equal(((apiCalls[0].body as FormData).get("image") as File).size, 2048);
    assert.ok(revalidated.includes("/listing"));

    resetNext();
    cookieJar.set("tastylife_owner_session", { value: "tok-1" });
    // Refused in the portal's language: French by default.
    const pdf = form({ restaurant: RESTAURANT, kind: "logo" });
    pdf.set("image", new File([new Uint8Array(10)], "menu.pdf", { type: "application/pdf" }));
    assert.deepEqual(await actions.uploadRestaurantPicture(null, pdf), { ok: false, message: "Utilisez une image JPEG, PNG ou WebP." });

    const huge = form({ restaurant: RESTAURANT, kind: "cover" });
    huge.set("image", new File([new Uint8Array(5 * 1024 * 1024 + 1)], "big.jpg", { type: "image/jpeg" }));
    assert.equal((await actions.uploadRestaurantPicture(null, huge)).ok, false);

    assert.equal((await actions.uploadRestaurantPicture(null, form({ restaurant: RESTAURANT, kind: "banner" }))).ok, false);
    assert.equal(apiCalls.length, 0);
  });

  it("shows the API's reason when it refuses the picture", async () => {
    apiAnswers(() => apiError(422, "VALIDATION_FAILED", "Invalid.", { image: ["This picture is too small. Use one at least 800 × 450 pixels."] }));
    const data = form({ branch: BRANCH });
    data.set("image", new File([new Uint8Array(100)], "small.png", { type: "image/png" }));

    const result = await actions.uploadBranchCover(null, data);

    assert.equal(result.ok, false);
    assert.match(result.message, /too small/);
  });

  it("removes a picture", async () => {
    const result = await actions.removeRestaurantPicture(null, form({ restaurant: RESTAURANT, kind: "logo" }));

    assert.equal(result.ok, true);
    assert.equal(apiCalls[0].method, "DELETE");
    assert.equal(apiCalls[0].path, `/owner/restaurants/${RESTAURANT}/images/logo`);
  });
});

describe("menu extras (G-125)", () => {
  it("shows combos at their bundle price in the menu's currency, and each dish's marks", async () => {
    answer({
      [`/owner/branches/${BRANCH}/menu/combos`]: [
        { id: "c-1", name: "Lunch deal", description: null, price_centimes: 1000000, active: true, position: 0,
          items: [{ item_id: DISH, name: "Lab Classic", quantity: 1 }, { item_id: FRIES, name: "Fries", quantity: 2 }] },
      ],
      [`/owner/branches/${BRANCH}/menu`]: {
        branch: { id: BRANCH, name: "Gombe", currency: "CDF" },
        categories: [{ id: "cat-1", name: "Burgers", serving_times: [{ weekday: 0, starts_at: "07:00", ends_at: "11:00" }], items: [
          { id: DISH, name: "Lab Classic", allergens: [{ code: "gluten", label: "Gluten" }], dietary: [], photos: [], own_serving_times: [] },
        ] }],
      },
    });

    // Combos have their own tab (agreed design); the marks are on Options and extras.
    view = await render(await ExtrasPage({ searchParams: Promise.resolve({ show: "combos" }) }));

    assert.match(view.text(), /Lunch deal/);
    assert.match(view.text(), /10 000 FC/);
    assert.match(view.text(), /Lab Classic \+ 2 × Fries/);
    await view.unmount();
    view = await render(await ExtrasPage());
    assert.equal((view.get('input[name="allergens"][value="gluten"]') as HTMLInputElement).checked, true);
    // Monday is ticked for the category.
    assert.equal((view.get('input[name="days"][value="0"]') as HTMLInputElement).checked, true);
  });

  it("shows the saving, asks before a price that saves nothing, and keeps what was typed when refused (S4, S11)", async () => {
    const menu = {
      branch: { id: BRANCH, name: "Gombe", currency: "CDF" },
      categories: [{ id: "cat-1", name: "Burgers", serving_times: [], items: [
        { id: DISH, name: "Lab Classic", price_centimes: 850000, allergens: [], dietary: [], photos: [], own_serving_times: [] },
        { id: FRIES, name: "Fries", price_centimes: 300000, allergens: [], dietary: [], photos: [], own_serving_times: [] },
      ] }],
    };
    let refuse = true;
    apiAnswers((call: ApiCall) => {
      if (call.path === "/owner/restaurants") return { body: { data: restaurants } };
      if (call.method === "POST" && call.path.endsWith("/menu/combos")) {
        return refuse ? apiError(422, "VALIDATION_FAILED", "Invalid", { name: ["That name is already used."] }) : { body: { data: {} } };
      }
      if (call.path.endsWith("/menu/combos")) return { body: { data: [] } };
      if (call.path.startsWith(`/owner/branches/${BRANCH}/menu`)) return { body: { data: menu } };
      return { body: { data: null } };
    });

    view = await render(await ExtrasPage({ searchParams: Promise.resolve({ show: "combos" }) }));
    await click(view.byText("+ New combo", "button") as HTMLButtonElement);
    const name = view.get('input[name="name"]') as HTMLInputElement;
    const price = view.get('input[name="price"]') as HTMLInputElement;
    const add = view.byText("Add combo", "button") as HTMLButtonElement;

    await type(name, "Lunch deal");
    await click(view.get(`input[name="items"][value="${DISH}"]`));
    await click(view.get(`input[name="items"][value="${FRIES}"]`));
    await type(price, "10000");
    assert.match(view.text(), /Bought separately: 11 500 FC\. The customer saves 1 500 FC\./);

    // 12 000 FC is more than the dishes: asked first, Add waits.
    await type(price, "12000");
    assert.match(view.text(), /saves the customer nothing/);
    assert.equal(add.disabled, true);
    await click(view.byText("Sell it at this price anyway").querySelector("input")!);
    assert.equal(add.disabled, false);

    await submit(view.get('input[name="price"]').closest("form")!);
    await settle();
    await settle();
    const sent = apiCalls.find((c) => c.method === "POST")!;
    assert.equal((sent.body as { confirm_no_saving?: boolean }).confirm_no_saving, true);
    assert.match(view.text(), /That name is already used\./);
    // Everything typed is still there.
    assert.equal(name.value, "Lunch deal");
    assert.equal(price.value, "12000");
    assert.equal((view.get(`input[name="items"][value="${DISH}"]`) as HTMLInputElement).checked, true);

    refuse = false;
    await type(name, "Lunch deal 2");
    await submit(view.get('input[name="price"]').closest("form")!);
    await settle();
    await settle();
    assert.equal(name.value, "", "emptied once saved");
  });

  it("refuses a combo with one dish or a price that is not a number before calling the API", async () => {
    assert.equal((await actions.saveCombo(null, form({ branch: BRANCH, name: "Solo", price: "100", items: [DISH] }))).ok, false);
    assert.equal((await actions.saveCombo(null, form({ branch: BRANCH, name: "Deal", price: "abc", items: [DISH, FRIES] }))).ok, false);
    assert.equal(apiCalls.length, 0);

    await actions.saveCombo(null, form({ branch: BRANCH, name: "Deal", price: "9 500,50", items: [DISH, FRIES] }));
    assert.equal(apiCalls[0].path, `/owner/branches/${BRANCH}/menu/combos`);
    assert.equal((apiCalls[0].body as { price_centimes: number }).price_centimes, 950050);
  });

  it("sends serving times for the ticked days, and none for all day", async () => {
    await actions.saveServingTimes(null, form({ branch: BRANCH, target: "categories", id: DISH, days: ["0", "4"], starts_at: "07:00", ends_at: "10:30" }));
    assert.deepEqual(apiCalls[0].body, { windows: [
      { weekday: 0, starts_at: "07:00", ends_at: "10:30" },
      { weekday: 4, starts_at: "07:00", ends_at: "10:30" },
    ] });

    await actions.saveServingTimes(null, form({ branch: BRANCH, target: "items", id: DISH, starts_at: "07:00", ends_at: "10:30" }));
    assert.deepEqual(apiCalls[1].body, { windows: [] });

    const backwards = await actions.saveServingTimes(null, form({ branch: BRANCH, target: "items", id: DISH, days: ["1"], starts_at: "11:00", ends_at: "10:00" }));
    assert.equal(backwards.ok, false);
    assert.equal(apiCalls.length, 2);
  });
});

describe("payments (G-110, G-123)", () => {
  it("lists statements with their downloads and the commission in force", async () => {
    answer({
      [`/owner/restaurants/${RESTAURANT}/statements`]: [{
        id: "s-1", number: "SR-20261124-ABC123", currency: "CDF", period_start: "2026-11-23T23:00:00+00:00",
        period_end: "2026-11-30T23:00:00+00:00", line_count: 2, gross_minor: 3000000, commission_minor: 550000,
        adjustments_minor: -100000, net_minor: 2350000, status: "paid", paid_at: "2026-12-02T10:00:00+00:00", payment_reference: "BANK-77",
      }],
      [`/owner/restaurants/${RESTAURANT}/commission`]: {
        current: { id: "r-1", percent_bps: 1500, fixed_minor: 50000, currency: "CDF", effective_from: "2026-11-01T00:00:00+00:00", effective_to: null, note: null },
        history: [],
      },
      [`/owner/restaurants/${RESTAURANT}/disputes`]: [],
    });

    view = await render(await MoneyPage());

    assert.match(view.text(), /SR-20261124-ABC123/);
    assert.match(view.text(), /23 500 FC to pay/);
    assert.match(view.text(), /BANK-77/);
    assert.match(view.text(), /15% \+ 500 FC/);
    assert.match(view.text(), /per delivered order/);
    assert.ok(view.get('a[href="/statements/s-1/pdf"]'));
  });

  it("review F1: a week of cash pickups shows what the restaurant owes TastyLife", async () => {
    answer({
      [`/owner/restaurants/${RESTAURANT}/statements`]: [{
        id: "s-2", number: "SR-20261124-CASH01", currency: "CDF", period_start: "2026-11-23T23:00:00+00:00",
        period_end: "2026-11-30T23:00:00+00:00", line_count: 1, gross_minor: 1000000, commission_minor: 100000,
        adjustments_minor: 0, cash_held_minor: 1000000, net_minor: -100000, balance: "owed_by_party",
        status: "carried_forward", paid_at: null, payment_reference: null,
      }],
      [`/owner/restaurants/${RESTAURANT}/commission`]: { current: null, history: [] },
      [`/owner/restaurants/${RESTAURANT}/disputes`]: [],
    });

    view = await render(await MoneyPage());

    // The cash taken at the counter has its own column, and the sheet writes the sum out.
    assert.match(view.text(), /Cash taken/);
    assert.match(view.text(), /10[\s\u202f\u00a0]000 FC/);
    assert.match(view.text(), /1 000 FC owed to TastyLife/);
    // PR #50 review 4: carried to the next statement, not collected by hand.
    assert.match(view.text(), /Taken off your next statement/);
    assert.doesNotMatch(view.text(), /-1 000 FC to pay/);
  });

  it("opens a dispute on an order with a key, and passes on a refusal", async () => {
    const order = "55555555-5555-5555-5555-555555555555";
    await actions.openDispute(null, form({ order, reason_code: "commission_incorrect", description: "Wrong rate" }));
    assert.deepEqual(apiCalls[0].body, { reason_code: "commission_incorrect", description: "Wrong rate" });
    assert.ok(apiCalls[0].headers["Idempotency-Key"] ?? apiCalls[0].headers["idempotency-key"]);

    apiAnswers(() => apiError(409, "DISPUTE_NOT_ALLOWED", "There is already an open dispute on this order."));
    const refused = await actions.openDispute(null, form({ order, reason_code: "other", description: "More details" }));
    assert.deepEqual(refused, { ok: false, message: "There is already an open dispute on this order." });
  });

  it("asks what happened before sending a dispute (QA D11)", async () => {
    const order = "55555555-5555-5555-5555-555555555555";
    const result = await actions.openDispute(null, form({ order, reason_code: "other", description: " " }));
    assert.equal(result.ok, false);
    assert.equal(apiCalls.length, 0);
  });

  it("says a refund is taken off the next statement, and marks older orders on a statement (QA D10, S1)", async () => {
    answer({
      [`/owner/restaurants/${RESTAURANT}/statements`]: [{
        id: "s-3", number: "SR-20261129-OLD001", currency: "CDF", period_start: "2026-11-28T23:00:00+00:00",
        period_end: "2026-12-05T23:00:00+00:00", line_count: 505, gross_minor: 3000000, commission_minor: 0,
        adjustments_minor: 0, net_minor: 3000000, status: "issued", paid_at: null, payment_reference: null,
        earlier: { line_count: 412, gross_minor: 2000000, earliest_at: "2026-11-05T10:00:00+00:00" },
      }],
      [`/owner/restaurants/${RESTAURANT}/commission`]: { current: null, history: [] },
      [`/owner/restaurants/${RESTAURANT}/disputes`]: [{
        id: "d-1", order_id: "o-1", order_reference: "TL-ZKOW5F", opened_by_party: "customer", reason: "Items missing", description: "1 × Fanta",
        status: "resolved", resolution_code: "refund_customer", resolution_amount_minor: 500000, currency: "CDF", created_at: "2026-12-05T10:00:00+00:00",
      }],
    });

    view = await render(await MoneyPage());

    assert.match(view.text(), /5[\s\u202f\u00a0]000 FC will be taken off your next statement/);
    assert.match(view.get('[data-testid="statement-earlier"]').textContent ?? "", /412 orders from before this period/);
  });
});
