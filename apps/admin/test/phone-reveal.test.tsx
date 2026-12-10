/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, resetNext, type ApiCall } from "./support/next.ts";
import { render, settle, submit, type Rendered } from "./support/dom.tsx";
import { mayRevealPhone } from "../src/lib/contact.ts";

/**
 * "Show number": customers' and drivers' phone numbers are masked on the
 * console's pages; the full number is asked for on request, from its own
 * API route, which checks a permission and records every look.
 */
let actions: typeof import("../src/lib/contact-actions.ts");
let RevealPhone: typeof import("../src/components/reveal-phone.tsx").RevealPhone;
let OrderPage: typeof import("../src/app/(console)/orders/[order]/page.tsx").default;

before(async () => {
  actions = await import("../src/lib/contact-actions.ts");
  ({ RevealPhone } = await import("../src/components/reveal-phone.tsx"));
  OrderPage = (await import("../src/app/(console)/orders/[order]/page.tsx")).default;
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

const ORDER = "11111111-2222-3333-4444-555555555555";

function form(fields: Record<string, string>): FormData {
  const data = new FormData();
  for (const [key, value] of Object.entries(fields)) data.set(key, value);
  return data;
}

describe("the show-number action", () => {
  it("asks the API with a POST to the route for an order's customer, a customer or a driver", async () => {
    apiAnswers(() => ({ body: { data: { phone: "+243891234567" } } }));

    for (const [target, path] of [
      ["order", `/admin/orders/${ORDER}/customer-phone`],
      ["customer", `/admin/customers/${ORDER}/phone`],
      ["driver", `/admin/drivers/${ORDER}/phone`],
    ] as const) {
      const result = await actions.revealPhone(null, form({ target, id: ORDER }));
      const call = apiCalls[apiCalls.length - 1] as ApiCall;
      assert.equal(call.method, "POST");
      assert.equal(call.path, path);
      assert.deepEqual(result, { ok: true, phone: "+243891234567", message: "" });
    }
  });

  it("does not call the API for anything but a known target and an id", async () => {
    const odd = await actions.revealPhone(null, form({ target: "accounts", id: ORDER }));
    const bad = await actions.revealPhone(null, form({ target: "order", id: "../../admin" }));

    assert.equal(apiCalls.length, 0);
    assert.equal(odd.ok, false);
    assert.equal(bad.ok, false);
  });

  it("shows the API's refusal to an administrator not allowed to see the number", async () => {
    apiAnswers(() => apiError(403, "FORBIDDEN", "You do not have permission to do that."));

    const result = await actions.revealPhone(null, form({ target: "order", id: ORDER }));

    assert.deepEqual(result, { ok: false, phone: null, message: "You do not have permission to do that." });
  });
});

describe("the show-number button", () => {
  it("shows the masked number, and the full one as a phone link once pressed", async () => {
    const sent: string[] = [];
    const reveal = async (_state: unknown, data: FormData) => {
      sent.push(`${String(data.get("target"))}:${String(data.get("id"))}`);
      return { ok: true, phone: "+243891234567", message: "" };
    };
    view = await render(<RevealPhone masked="••••••••4567" target="order" id={ORDER} allowed action={reveal} />);

    assert.match(view.text(), /••••••••4567/);
    assert.doesNotMatch(view.text(), /891234567/);

    await submit(view.get("form"));
    await settle();

    assert.deepEqual(sent, [`order:${ORDER}`]);
    assert.ok(view.get('a[href="tel:+243891234567"]'));
  });

  it("has no button for an administrator not allowed, and a dash when there is no number", async () => {
    view = await render(<RevealPhone masked="••••••••4567" target="driver" id={ORDER} allowed={false} />);
    assert.match(view.text(), /••••••••4567/);
    assert.equal(view.container.querySelector("button"), null);
    await view.unmount();

    view = await render(<RevealPhone masked={null} target="driver" id={ORDER} allowed />);
    assert.equal(view.text(), "—");
  });

  it("is in French", async () => {
    view = await render(<RevealPhone masked="••••••••4567" target="customer" id={ORDER} allowed />, "fr");
    assert.match(view.text(), /Afficher le numéro/);
  });

  it("is offered only to holders of admin.contact.reveal (or when the console cannot tell)", () => {
    assert.equal(mayRevealPhone(["admin.order.view", "admin.contact.reveal"]), true);
    assert.equal(mayRevealPhone(["admin.order.view"]), false);
    assert.equal(mayRevealPhone(null), true);
  });
});

describe("the order page", () => {
  const order = {
    id: ORDER, reference: "TL-AB12CD", status: "delivered", status_label: "Delivered", restaurant: "Burger Lab", branch: "Gombe",
    customer_name: "Didier Mbuyi", item_count: 1, total_centimes: 1100000, currency: "CDF", placed_at: null, scheduled_for: null,
    customer: { name: "Didier Mbuyi", phone: "••••••••4567" }, delivery_area: "Gombe", payment_state: "paid", payment_method: "cash",
    payment_due_at: null, paid_at: null, subtotal_centimes: 1000000, delivery_fee_centimes: 100000, small_order_fee_centimes: 0,
    busy_fee_centimes: 0, busy_fee_driver_share_centimes: 0, busy_fee_rule_id: null, tax: { tax_centimes: 0, rate_basis_points: null, inclusive: true, label: null }, fulfilment: "delivery", adjustments: [],
    delivery_failures: [], on_risk_hold: false, risk_flags: [], delivered_at: null, cancelled_at: null, tip_centimes: 0, tip_source: null,
    tip_added_at: null, leave_at_door: false, released_at: null, cash_collected_centimes: null, cash_collected_at: null,
    cancellation_reason: null, cancellation_code: null, cancellation_message: null, items: [], events: [], deliveries: [],
  };

  function answers(permissions: string[]) {
    return (call: ApiCall) =>
      call.path.startsWith("/auth/me")
        ? { body: { data: { user: { name: "Grace", role: "tastylife_admin", permissions } } } }
        : { body: { data: order } };
  }

  it("shows the customer's number masked, with \"Show number\" for those allowed", async () => {
    apiAnswers(answers(["admin.order.view", "admin.contact.reveal"]));
    view = await render(await OrderPage({ params: Promise.resolve({ order: ORDER }) }));

    assert.match(view.text(), /Didier Mbuyi/);
    assert.match(view.text(), /••••••••4567/);
    assert.ok(view.get('input[name="target"][value="order"]'));
    assert.ok(view.get(`input[name="id"][value="${ORDER}"]`));
    assert.match(view.text(), /Show number/);
    // Opening the page asks for nothing in full.
    assert.ok(!apiCalls.some((c) => c.path.includes("customer-phone")));
  });

  it("has no \"Show number\" for an administrator without the permission", async () => {
    apiAnswers(answers(["admin.order.view"]));
    view = await render(await OrderPage({ params: Promise.resolve({ order: ORDER }) }));

    assert.match(view.text(), /••••••••4567/);
    assert.doesNotMatch(view.text(), /Show number/);
  });
});
