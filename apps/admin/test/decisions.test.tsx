/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, resetNext, revalidated } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";
import { trustAnswer } from "./support/trust.ts";

/**
 * The operations screens (audits G-115, G-118, G-120, G-121, G-131),
 * rendered from what the API answers, and the actions behind them.
 */
type Page<P> = (props: P) => Promise<React.ReactElement>;

let PricingPage: Page<Record<string, never>>;
let RiskPage: Page<{ searchParams: Promise<{ status?: string }> }>;
let FailuresPage: Page<{ searchParams: Promise<{ status?: string }> }>;
let FailurePage: Page<{ params: Promise<{ failure: string }> }>;
let ApplicationsPage: Page<{ searchParams: Promise<{ status?: string }> }>;
let DocumentsPage: Page<{ searchParams: Promise<{ days?: string }> }>;
let ops: typeof import("../src/lib/decision-actions.ts");

before(async () => {
  PricingPage = (await import("../src/app/(console)/pricing/page.tsx")).default as unknown as Page<Record<string, never>>;
  RiskPage = (await import("../src/app/(console)/risk/page.tsx")).default as unknown as typeof RiskPage;
  FailuresPage = (await import("../src/app/(console)/delivery-failures/page.tsx")).default as unknown as typeof FailuresPage;
  FailurePage = (await import("../src/app/(console)/delivery-failures/[failure]/page.tsx")).default as unknown as typeof FailurePage;
  ApplicationsPage = (await import("../src/app/(console)/applications/page.tsx")).default as unknown as typeof ApplicationsPage;
  DocumentsPage = (await import("../src/app/(console)/drivers/documents/page.tsx")).default as unknown as typeof DocumentsPage;
  ops = await import("../src/lib/decision-actions.ts");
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

function form(fields: Record<string, string>): FormData {
  const data = new FormData();
  for (const [key, value] of Object.entries(fields)) data.set(key, value);
  return data;
}

const last = () => apiCalls[apiCalls.length - 1];
const search = <T,>(value: T) => ({ searchParams: Promise.resolve(value) });

describe("delivery fees and tax (G-115)", () => {
  it("lists rules and rates and says what applies where none is set", async () => {
    apiAnswers(() => ({
      body: {
        data: {
          fee_rules: [
            {
              id: "r-1", name: "Kinshasa", zone: null, base_fee_centimes: 150000, per_ring_centimes: 50000,
              max_fee_centimes: null, distance_bands: [{ up_to_rings: 3, fee_centimes: 100000 }],
              minimum_order_centimes: 500000, small_order_threshold_centimes: null, small_order_fee_centimes: null,
              active: true, updated_at: null,
            },
          ],
          tax_rates: [
            { id: "t-1", country_code: "CD", city: null, label: "TVA", rate_basis_points: 1600, inclusive: false, applies_to_fees: false, active: true, updated_at: null },
          ],
          zones: [{ id: "z-1", name: "Gombe", active: true }],
          fallback: { base_fee_centimes: 150000, per_ring_centimes: 50000, max_fee_centimes: 900000 },
        },
      },
    }));

    view = await render(await PricingPage({}));

    assert.equal(apiCalls[0]?.path, "/admin/pricing");
    assert.match(view.text(), /Where no rule applies/);
    assert.match(view.text(), /Kinshasa/);
    assert.match(view.text(), /TVACD/);
    assert.match(view.text(), /up to 3 rings: 1 000 FC/);
    assert.equal((view.get('[data-card] textarea[name="distance_bands"]') as HTMLTextAreaElement).value, "3: 1000");
  });

  it("sends francs as centimes, distance bands and a new rule's zone", async () => {
    apiAnswers(() => ({ body: { data: {} } }));

    const result = await ops.saveFeeRule(null, form({
      id: "", name: "Gombe", zone_id: "z-1", base_fee: "1 500", per_ring: "500", max_fee: "",
      distance_bands: "3: 1000\n8: 2 000", minimum_order: "5000", small_order_threshold: "", small_order_fee: "", currency: "USD", active: "on",
    }));

    assert.equal(result.ok, true);
    assert.equal(last()?.method, "POST");
    assert.equal(last()?.path, "/admin/pricing/fee-rules");
    assert.deepEqual(last()?.body, {
      name: "Gombe", base_fee_centimes: 150000, per_ring_centimes: 50000, max_fee_centimes: null,
      distance_bands: [{ up_to_rings: 3, fee_centimes: 100000 }, { up_to_rings: 8, fee_centimes: 200000 }],
      minimum_order_centimes: 500000, small_order_threshold_centimes: null, small_order_fee_centimes: null,
      // The amounts' currency goes with them (G-40).
      currency: "USD", active: true, zone_id: "z-1",
    });
    assert.ok(revalidated.includes("/pricing"));
  });

  it("refuses a band it cannot read, without calling the API", async () => {
    const result = await ops.saveFeeRule(null, form({ id: "", name: "x", distance_bands: "three: lots" }));

    assert.equal(result.ok, false);
    assert.equal(apiCalls.length, 0);
  });

  it("sends a tax rate as basis points", async () => {
    apiAnswers(() => ({ body: { data: {} } }));

    await ops.saveTaxRate(null, form({ id: "", country_code: "cd", city: "", label: "TVA", rate_percent: "16", inclusive: "on", active: "on" }));

    assert.deepEqual(last()?.body, {
      label: "TVA", rate_basis_points: 1600, inclusive: true, applies_to_fees: false, active: true, country_code: "CD", city: null,
    });
  });
});

describe("risk (G-118)", () => {
  it("lists open flags with what each rule saw, and the thresholds", async () => {
    apiAnswers((call) =>
      call.path.startsWith("/admin/risk/rules") || call.path.startsWith("/admin/risk/decisions") || call.path.startsWith("/admin/risk/blocks")
        ? trustAnswer(call.path)
        : call.path.startsWith("/admin/risk/flags")
        ? {
            body: {
              data: [
                {
                  id: "f-1", rule: "new_account_cash", subject_type: "customer",
                  details: { account_age_days: 1, order_total_centimes: 6000000 }, status: "open",
                  customer: { id: "c-1", name: "Grace", phone: "••••••••0001", joined_at: null }, driver: null,
                  order: { id: "o-1", reference: "TL-ABC123", status: "placed", total_centimes: 6000000, on_risk_hold: true },
                  resolution_note: null, resolved_by: null, resolved_at: null, raised_at: null, updated_at: null,
                },
              ],
              meta: { total: 1 },
            },
          }
        : {
            body: {
              data: {
                hold_before_dispatch: true,
                failed_handover: { enabled: true, count: 5, window_hours: 24 },
                cancellations: { enabled: true, count: 3, window_days: 7 },
                new_account_cash: { enabled: true, account_age_days: 7, order_total_centimes: 5000000 },
                shared_device: { enabled: true, accounts: 3 },
              },
            },
          },
    );

    view = await render(await RiskPage(search({})));

    assert.match(view.text(), /New account, large cash order/);
    assert.match(view.text(), /Account 1 days old/);
    assert.match(view.text(), /TL-ABC123/);
    assert.match(view.text(), /Release to drivers/);
    // The number comes masked (NF-169); the customer's page has it in full.
    assert.match(view.text(), /••••••••0001/);
    assert.ok(view.get('a[href="/customers/c-1"]'));
    assert.equal((view.get('input[name="new_account_cash.order_total"]') as HTMLInputElement).value, "50000");
  });

  it("saves thresholds typed as numbers, with francs as centimes", async () => {
    apiAnswers(() => ({ body: { data: {} } }));

    await ops.saveRiskSettings(null, form({
      hold_before_dispatch: "on", "failed_handover.enabled": "on", "failed_handover.count": "6", "failed_handover.window_hours": "24",
      "cancellations.count": "4", "cancellations.window_days": "7", "new_account_cash.enabled": "on",
      "new_account_cash.account_age_days": "3", "new_account_cash.order_total": "40000", "shared_device.accounts": "2",
    }));

    const body = last()?.body as Record<string, Record<string, unknown>>;
    assert.equal(last()?.method, "PUT");
    assert.equal(body.hold_before_dispatch as unknown, true);
    assert.equal(body.failed_handover?.count, 6);
    assert.equal(body.cancellations?.enabled, false);
    assert.equal(body.new_account_cash?.order_total_centimes, 4000000);
  });

  it("releases a held order and says when the API refuses", async () => {
    apiAnswers(() => apiError(409, "INVALID_STAGE_TRANSITION", "That step is not available yet.", { hint: "This order is not on hold." }));

    const result = await ops.releaseHold(null, form({ order: "o-1" }));

    assert.equal(last()?.path, "/admin/orders/o-1/release-hold");
    assert.equal(result.ok, false);
    assert.match(result.message, /not on hold/);
  });
});

describe("failed deliveries (G-131)", () => {
  it("shows the reason, what the customer was told, the photo and how to close it", async () => {
    apiAnswers(() => ({
      body: {
        data: [
          {
            id: "11111111-1111-1111-1111-111111111111", reason: "customer_unreachable",
            customer_message: "Your driver waited at your address but could not reach you.", note: "Called three times",
            has_photo: true, lat: -4.3, lng: 15.3, food_instruction: "return", reported_at: "2026-12-03T09:00:00+00:00",
            status: "open", resolution_note: null, refund_due: false, resolved_at: null, resolved_by: null, driver: "Patrick",
            order: { id: "o-1", reference: "TL-XYZ", status: "picked_up", restaurant: "Burger Lab", customer_name: "Grace", customer_phone: "••••••••0001", total_centimes: 1100000, payment_state: "cash_on_delivery" },
          },
        ],
        meta: { total: 1 },
      },
    }));

    view = await render(await FailuresPage(search({})));

    assert.match(view.text(), /Customer not reachable/);
    assert.match(view.text(), /taken back to the restaurant/);
    assert.match(view.text(), /could not reach you/);
    assert.ok(view.get('a[href="/failure-evidence/11111111-1111-1111-1111-111111111111"]'));
    assert.match(view.text(), /Close: food returned/);
    // Masked in the list (NF-169), with the way to the full number.
    assert.match(view.text(), /••••••••0001/);
    assert.ok(view.get('a[href="/delivery-failures/11111111-1111-1111-1111-111111111111"]'));
  });

  it("shows the customer's number masked on the failure's own page, with \"Show number\" for the order", async () => {
    const id = "11111111-1111-1111-1111-111111111111";
    apiAnswers(() => ({
      body: {
        data: {
          id, reason: "customer_unreachable", customer_message: "Your driver waited at your address but could not reach you.", note: null,
          has_photo: false, lat: null, lng: null, food_instruction: "return", reported_at: "2026-12-03T09:00:00+00:00",
          status: "open", resolution_note: null, refund_due: false, resolved_at: null, resolved_by: null, driver: "Patrick",
          order: { id: "o-1", reference: "TL-XYZ", status: "picked_up", restaurant: "Burger Lab", customer_name: "Grace", customer_phone: "••••••••0001", total_centimes: 1100000, payment_state: "cash_on_delivery" },
        },
      },
    }));

    view = await render(await FailurePage({ params: Promise.resolve({ failure: id }) }));

    assert.equal(apiCalls[0]?.path, `/admin/delivery-failures/${id}`);
    assert.match(view.text(), /••••••••0001/);
    assert.equal(view.container.querySelector('a[href^="tel:"]'), null);
    // The button asks for the order's customer (audited by the API).
    assert.ok(view.get('input[name="target"][value="order"]'));
    assert.ok(view.get('input[name="id"][value="o-1"]'));
    assert.match(view.text(), /Show number/);
    assert.match(view.text(), /recorded in the audit trail/);
    assert.match(view.text(), /Close: food returned/);
  });

  it("does not ask the API for a failure id that is not one", async () => {
    view = await render(await FailurePage({ params: Promise.resolve({ failure: "../admin" }) }));

    assert.equal(apiCalls.length, 0);
    assert.match(view.text(), /could not be found/);
  });

  it("closes one with what happened to the food", async () => {
    apiAnswers(() => ({ body: { data: {} } }));

    await ops.resolveFailure(null, form({ failure: "f-1", outcome: "discarded", note: "" }));

    assert.equal(last()?.path, "/admin/delivery-failures/f-1/resolve");
    assert.deepEqual(last()?.body, { outcome: "discarded", note: null });
    assert.match(String(last()?.headers["Idempotency-Key"] ?? last()?.headers["idempotency-key"]), /^[0-9a-f]{64}$/);
  });
});

describe("restaurant applications (G-120)", () => {
  it("lists waiting applications with approve and reject", async () => {
    apiAnswers(() => ({
      body: {
        data: [
          {
            id: "a-1", restaurant_name: "Mama's Kitchen", contact_name: "Didier", email: "didier@mama.test", phone: "+243",
            city: "Kinshasa", address: "12 Av.", cuisine: "Congolese", branch_count: 2, message: null, status: "submitted",
            decision_reason: null, decided_by: null, decided_at: null, submitted_at: null, restaurant: null,
          },
        ],
        meta: { total: 1 },
      },
    }));

    view = await render(await ApplicationsPage(search({})));

    assert.match(view.text(), /Mama's Kitchen/);
    assert.match(view.text(), /2 branches/);
    assert.match(view.text(), /Approve and invite the owner/);
  });

  it("needs a reason to reject, and says when the owner could not be emailed", async () => {
    const refused = await ops.decideApplication(null, form({ application: "a-1", decision: "reject", note: "" }));
    assert.equal(refused.ok, false);
    assert.equal(apiCalls.length, 0);

    apiAnswers(() => ({ body: { data: { invitation_sent: false } } }));
    const approved = await ops.decideApplication(null, form({ application: "a-1", decision: "approve", note: "" }));

    assert.equal(last()?.path, "/admin/restaurant-applications/a-1/approve");
    assert.match(approved.message, /could not be sent/);
  });
});

describe("expiring driver documents (G-121)", () => {
  it("lists what expires and who is off the road", async () => {
    apiAnswers(() => ({
      body: {
        data: [
          { document_id: "doc-1", type: "licence", expires_on: "2026-12-01", days_left: -2, expired: true, required: true, renewal_pending: true, driver: { id: "d-1", name: "Patrick", availability: "offline" } },
          { document_id: "doc-2", type: "insurance", expires_on: "2026-12-20", days_left: 17, expired: false, required: true, renewal_pending: false, driver: { id: "d-2", name: "Joel", availability: "online" } },
        ],
      },
    }));

    view = await render(await DocumentsPage(search({ days: "30" })));

    assert.equal(apiCalls[0]?.path, "/admin/drivers/documents/expiring?within_days=30");
    assert.match(view.text(), /Expired: off the road/);
    assert.match(view.text(), /Renewal waiting for review/);
    assert.match(view.text(), /17 days left/);
  });

  it("approves a renewal with its date", async () => {
    apiAnswers(() => ({ body: { data: {} } }));

    await ops.reviewDocument(null, form({ driver: "d-1", document: "doc-1", decision: "approved", expires_on: "2031-12-01" }));

    assert.equal(last()?.path, "/admin/drivers/d-1/documents/doc-1/review");
    assert.deepEqual(last()?.body, { decision: "approved", expires_on: "2031-12-01", note: null });
  });
});

describe("busy-time delivery fee (G-124)", () => {
  it("shows the rules and each city's demand now", async () => {
    apiAnswers(() => ({
      body: {
        data: {
          fee_rules: [], tax_rates: [], zones: [],
          fallback: { base_fee_centimes: 150000, per_ring_centimes: 50000, max_fee_centimes: 900000 },
          busy_fee_rules: [{
            id: "b-1", name: "Weekday lunch", city: { id: "c-1", name: "Kinshasa" }, days: [0, 1, 2, 3, 4],
            starts_at: "11:30", ends_at: "14:00", demand_ratio_basis_points: null, demand_min_waiting: 3,
            surcharge_type: "percent", surcharge_value: 2500, max_surcharge_centimes: 100000, currency: "CDF",
            driver_share_basis_points: 5000, active: true, updated_at: null,
          }],
          cities: [{ id: "c-1", name: "Kinshasa", timezone: "Africa/Kinshasa", currency: "CDF", demand: { waiting: 6, online: 4, measured_at: "2026-12-08T10:00:00Z" } }],
        },
      },
    }));

    view = await render(await PricingPage({}));

    assert.match(view.text(), /Weekday lunch/);
    assert.match(view.text(), /6 orders waiting for a driver, 4 drivers online/);
    assert.equal((view.get('input[name="surcharge_percent"]') as HTMLInputElement).value, "25");
  });

  it("sends a rule as the API counts it: weekdays, basis points, centimes", async () => {
    apiAnswers(() => ({ body: { data: {} } }));
    const data = form({
      id: "", name: "Lunch", city_id: "c-1", starts_at: "11:30", ends_at: "14:00", demand_ratio: "1,5",
      demand_min_waiting: "4", surcharge_type: "percent", surcharge_percent: "25", max_surcharge: "1 000",
      currency: "CDF", driver_share_percent: "50", active: "on",
    });
    data.append("days", "0");
    data.append("days", "4");

    const result = await ops.saveBusyRule(null, data);

    assert.equal(result.ok, true);
    assert.equal(last()?.path, "/admin/pricing/busy-fee-rules");
    assert.deepEqual(last()?.body, {
      name: "Lunch", city_id: "c-1", days: [0, 4], starts_at: "11:30", ends_at: "14:00",
      demand_ratio_basis_points: 15000, demand_min_waiting: 4, surcharge_type: "percent", surcharge_value: 2500,
      max_surcharge_centimes: 100000, currency: "CDF", driver_share_basis_points: 5000, active: true,
    });
  });

  it("previews what a rule would charge without saving it", async () => {
    apiAnswers(() => ({
      body: { data: { applies: true, reason: "demand", currency: "CDF", busy_fee_centimes: 30000, driver_share_centimes: 15000, customer_pays_centimes: 230000 } },
    }));

    const result = await ops.previewBusyRule(null, form({
      name: "", surcharge_type: "fixed", surcharge_amount: "300", demand_ratio: "2", preview_fee: "2000",
      preview_waiting: "10", preview_online: "4",
    }));

    assert.equal(last()?.path, "/admin/pricing/busy-fee-rules/preview");
    const body = last()?.body as Record<string, unknown>;
    assert.equal(body.delivery_fee_centimes, 200000);
    assert.equal(body.waiting_orders, 10);
    assert.equal(body.surcharge_value, 30000);
    assert.match(result.message, /too few drivers/);
    assert.equal(revalidated.length, 0);
  });
});
