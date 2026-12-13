/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, cookieJar, resetNext, type ApiCall } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/** The For later, Delivered and Cancelled lists (staging report, R12). */
let OrdersPage: typeof import("../src/app/(portal)/orders/page.tsx").default;

before(async () => {
  OrdersPage = (await import("../src/app/(portal)/orders/page.tsx")).default;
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

function answerWith(order: Record<string, unknown>): void {
  apiAnswers((call: ApiCall) => {
    if (call.path === "/owner/restaurants") {
      return { body: { data: [{ id: RESTAURANT, name: "Burger Lab", status: "active", branches: [{ id: BRANCH, name: "Gombe" }] }] } };
    }
    if (call.path.startsWith(`/owner/branches/${BRANCH}/orders`)) {
      return {
        body: {
          data: [{ id: "o-1", reference: "TL-1", item_count: 1, total_centimes: 500_000, currency: "CDF", customer_name: "Aimée K.", ...order }],
          meta: { total: 1, per_page: 25, current_page: 1 },
        },
      };
    }
    return { body: { data: null } };
  });
}

describe("order lists that span days", () => {
  it("shows the date with the time, and the customer, on a cancelled order", async () => {
    answerWith({ status: "cancelled", status_label: "Cancelled", placed_at: "2026-12-05T11:40:00Z" });
    view = await render(await OrdersPage({ searchParams: Promise.resolve({ status: "cancelled" }) }));

    assert.match(view.text(), /Placed 05 Dec 12:40/);
    assert.match(view.text(), /Aimée K\./);
  });

  it("names the customer on an order for later", async () => {
    answerWith({ status: "scheduled", status_label: "For later", placed_at: "2026-12-05T11:40:00Z", scheduled_for: "2026-12-06T18:00:00Z" });
    view = await render(await OrdersPage({ searchParams: Promise.resolve({ status: "scheduled" }) }));

    assert.match(view.text(), /Aimée K\./);
    assert.match(view.text(), /06 Dec 19:00/);
  });
});
