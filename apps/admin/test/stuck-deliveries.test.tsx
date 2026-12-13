/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, cookieJar, resetNext, revalidated } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";
import { waitLength } from "../src/lib/format.ts";

/**
 * Staging report bug 6, P3 and R5: long waits read as days and hours,
 * deliveries the system handed to operations come first on the overview,
 * and an administrator can mark a delivery delivered with a reason.
 */
let overview: typeof import("../src/lib/overview.ts");
let actions: typeof import("../src/lib/actions.ts");
let DeliveryControls: typeof import("../src/components/delivery-controls.tsx").DeliveryControls;

before(async () => {
  overview = await import("../src/lib/overview.ts");
  actions = await import("../src/lib/actions.ts");
  ({ DeliveryControls } = await import("../src/components/delivery-controls.tsx"));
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

describe("how long something has waited (bug 6)", () => {
  it("says days and hours instead of thousands of minutes", () => {
    // Staging showed "11318 min past the arrival time".
    assert.equal(waitLength(11318, "en"), "7 d 20 h");
    assert.equal(waitLength(11318, "fr"), "7 j 20 h");
    assert.equal(waitLength(185, "en"), "3 h 5 min");
    assert.equal(waitLength(120, "en"), "2 h");
    assert.equal(waitLength(7, "en"), "7 min");
    assert.equal(waitLength(-3, "en"), "0 min");
  });
});

describe("deliveries handed to operations (P3, bug 6)", () => {
  it("come first in the overview's list of problems", () => {
    const summary = {
      generated_at: "2026-12-09T11:00:00+00:00",
      currency: "CDF",
      timezone: "Africa/Kinshasa",
      today: { orders: 0, gmv_minor: 0, delivered: 0, cancelled: 0, average_delivery_minutes: null },
      same_day_last_week: { orders: 0, gmv_minor: 0, delivered: 0, cancelled: 0, average_delivery_minutes: null },
      live: { active_orders: 2, late_orders: 2, waiting_for_driver: 1, online_drivers: 0, free_drivers: 0, escalated: 2 },
      by_hour: { today: [], same_day_last_week: [] },
      support: { open_cases: 0, waiting_chats: 0 },
      late_orders: [],
      queues: {
        drivers_kyc: 0,
        restaurant_documents: 0,
        driver_payout_accounts: 0,
        restaurant_payout_accounts: 0,
        offers_to_review: 0,
        reported_reviews: 0,
        network_requests: 0,
      },
    };

    const list = overview.problems(summary, null, 0, null, null);
    assert.equal(list[0]?.id, "escalated");
    assert.equal(list[0]?.count, 2);
    assert.equal(list[0]?.href, "/deliveries?needs_help=1");
  });
});

describe("Mark delivered (R5)", () => {
  it("is offered only once the driver has the food", async () => {
    view = await render(<DeliveryControls deliveryId="d-1" canMarkDelivered />);
    assert.match(view.text(), /Mark as delivered/);
    await view.unmount();

    view = await render(<DeliveryControls deliveryId="d-1" />);
    assert.doesNotMatch(view.text(), /Mark as delivered/);
  });

  it("sends the reason and refuses without one", async () => {
    const form = (fields: Record<string, string>) => {
      const data = new FormData();
      for (const [key, value] of Object.entries(fields)) data.set(key, value);
      return data;
    };

    const refused = await actions.markDelivered(null, form({ delivery: "d-1", reason: "" }));
    assert.equal(refused.ok, false);
    assert.equal(apiCalls.length, 0);

    apiAnswers(() => ({ body: { data: { id: "d-1", stage: "delivered" } } }));
    const done = await actions.markDelivered(null, form({ delivery: "d-1", reason: "Customer confirmed by phone" }));

    assert.equal(done.ok, true);
    const call = apiCalls[apiCalls.length - 1];
    assert.equal(call?.path, "/admin/deliveries/d-1/mark-delivered");
    assert.equal(call?.method, "POST");
    assert.deepEqual(call?.body, { reason: "Customer confirmed by phone" });
    assert.ok(revalidated.includes("/deliveries/d-1"));
  });
});
