/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, cookieJar, resetNext, type ApiCall } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/** The dashboard, rendered from what the API answers. */
let DashboardPage: typeof import("../src/app/(portal)/page.tsx").default;

before(async () => {
  DashboardPage = (await import("../src/app/(portal)/page.tsx")).default;
});

const RESTAURANT = "11111111-1111-1111-1111-111111111111";
const BRANCH = "22222222-2222-2222-2222-222222222222";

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

describe("the dashboard's live orders (report item 16)", () => {
  it("labels the customer and the driver instead of showing a bare name", async () => {
    apiAnswers((call: ApiCall) => {
      if (call.path === "/owner/restaurants") {
        return { body: { data: [{ id: RESTAURANT, name: "Burger Lab", status: "active", branches: [{ id: BRANCH, name: "Gombe" }] }] } };
      }
      if (call.path.endsWith("/dashboard")) {
        return { body: { data: { scope: "branch", read_only: false, live_orders: 1, orders_by_status: {}, revenue_today_centimes: 0, delivered_today: 0, cancelled_today: 0, alerts: [] } } };
      }
      if (call.path.endsWith("/orders")) {
        return {
          body: {
            data: [
              {
                id: "o-1", reference: "TL-1", status: "on_the_way", status_label: "On the way", placed_at: null,
                item_count: 2, total_centimes: 1_000_000, currency: "CDF", customer_name: "Aimée K.",
                driver: { display_name: "Patrick", vehicle_type: null, vehicle_label: null, vehicle_plate: null, pickup_eta_at: null, stage: null, stage_label: null },
              },
            ],
          },
        };
      }
      return { body: { data: null } };
    });

    view = await render(await DashboardPage());

    assert.match(view.text(), /Customer: Aimée K\./);
    assert.match(view.text(), /Driver: Patrick/);
  });
});
