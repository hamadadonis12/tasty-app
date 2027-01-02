/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, resetNext, revalidated } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/**
 * Cities, finance, disputes, growth and support pages and their actions
 * (G-117, G-122, G-110, G-123, G-127, G-129), rendered from what the API
 * answers.
 */
let FinancePage: typeof import("../src/app/(console)/finance/page.tsx").default;
let StatementPage: typeof import("../src/app/(console)/finance/[statement]/page.tsx").default;
let DisputePage: typeof import("../src/app/(console)/disputes/[dispute]/page.tsx").default;
let SupportPage: typeof import("../src/app/(console)/support/page.tsx").default;
let CitiesPage: typeof import("../src/app/(console)/cities/page.tsx").default;
let actions: typeof import("../src/lib/operations-actions.ts");
let PaymentsPage: typeof import("../src/app/(console)/refunds/page.tsx").default;

before(async () => {
  FinancePage = (await import("../src/app/(console)/finance/page.tsx")).default;
  StatementPage = (await import("../src/app/(console)/finance/[statement]/page.tsx")).default;
  DisputePage = (await import("../src/app/(console)/disputes/[dispute]/page.tsx")).default;
  SupportPage = (await import("../src/app/(console)/support/page.tsx")).default;
  CitiesPage = (await import("../src/app/(console)/cities/page.tsx")).default;
  actions = await import("../src/lib/operations-actions.ts");
  PaymentsPage = (await import("../src/app/(console)/refunds/page.tsx")).default;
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

const statement = (over: Record<string, unknown> = {}) => ({
  id: "11111111-1111-1111-1111-111111111111",
  number: "SR-20261124-ABC123",
  party_type: "restaurant",
  party_id: "r-1",
  party_name: "Burger Lab",
  currency: "CDF",
  period_start: "2026-11-23T23:00:00+00:00",
  period_end: "2026-11-30T23:00:00+00:00",
  line_count: 2,
  gross_minor: 3000000,
  commission_minor: 550000,
  adjustments_minor: -100000,
  net_minor: 2350000,
  status: "issued",
  paid_at: null,
  payment_reference: null,
  created_at: "2026-12-01T02:00:00+00:00",
  ...over,
});

const form = (fields: Record<string, string>): FormData => {
  const data = new FormData();
  for (const [k, v] of Object.entries(fields)) data.set(k, v);
  return data;
};

describe("finance (G-110, G-122)", () => {
  it("lists statements and what is still owed, francs and dollars apart", async () => {
    apiAnswers((call) => {
      if (call.path.startsWith("/admin/statements")) {
        return { body: { data: [statement(), statement({ id: "s-2", number: "SR-2", currency: "USD", net_minor: 1250 })], meta: {} } };
      }
      if (call.path === "/admin/cities") return { body: { data: [] } };
      return { body: { data: [], meta: {} } };
    });

    view = await render(await FinancePage({ searchParams: Promise.resolve({}) }));

    assert.match(view.text(), /SR-20261124-ABC123/);
    assert.match(view.text(), /23 500 FC/);
    assert.match(view.text(), /\$12\.50/);
    assert.doesNotMatch(view.text(), /undefined|NaN/);
  });

  it("shows a statement's figures and its downloads", async () => {
    apiAnswers(() => ({ body: { data: { ...statement(), lines: [
      { kind: "order", reference: "TL-AAA111", occurred_at: "2026-11-26T12:00:00+00:00", gross_minor: 1000000, commission_minor: 200000, adjustment_minor: 0, net_minor: 800000 },
    ] } } }));

    view = await render(await StatementPage({ params: Promise.resolve({ statement: statement().id }) }));

    assert.match(view.text(), /TL-AAA111/);
    assert.ok(view.get(`a[href="/statements/${statement().id}/pdf"]`));
    assert.ok(view.get(`a[href="/statements/${statement().id}/csv"]`));
    assert.match(view.text(), /Mark as paid/);
  });

  it("marks a statement paid only with a reference, once per click", async () => {
    const empty = await actions.markStatementPaid(null, form({ statement: statement().id, payment_reference: "" }));
    assert.equal(empty.ok, false);
    assert.equal(apiCalls.length, 0);

    apiAnswers(() => ({ body: { data: statement({ status: "paid" }) } }));
    const done = await actions.markStatementPaid(null, form({ statement: statement().id, payment_reference: "BANK-77" }));

    assert.equal(done.ok, true);
    assert.equal(apiCalls[0].path, `/admin/statements/${statement().id}/paid`);
    assert.deepEqual(apiCalls[0].body, { payment_reference: "BANK-77", note: null });
    assert.ok(apiCalls[0].headers["Idempotency-Key"] ?? apiCalls[0].headers["idempotency-key"]);
    assert.ok(revalidated.includes("/finance"));
  });

  it("sends amounts typed in francs as minor units, and a percentage as basis points", async () => {
    await actions.addCommissionRule(null, form({
      restaurant: "22222222-2222-2222-2222-222222222222", percent: "15", fixed: "500", currency: "CDF", effective_from: "2026-12-01",
    }));
    assert.deepEqual(apiCalls[0].body, {
      percent_bps: 1500, fixed_minor: 50000, currency: "CDF", effective_from: "2026-12-01", note: null,
    });

    await actions.addAdjustment(null, form({ party_type: "driver", party_id: "d-1", amount: "-12,50", currency: "USD", reason_code: "penalty", note: "Late" }));
    assert.equal((apiCalls[1].body as { amount_minor: number }).amount_minor, -1250);
  });

  it("review F1: a statement the restaurant owes on says so, with the cash it already held", async () => {
    apiAnswers(() => ({ body: { data: { ...statement({ cash_held_minor: 1000000, net_minor: -100000, balance: "owed_by_party", gross_minor: 1000000, commission_minor: 100000, adjustments_minor: 0 }), lines: [
      { kind: "order", reference: "TL-PICKUP", occurred_at: "2026-11-26T12:00:00+00:00", gross_minor: 1000000, commission_minor: 100000, adjustment_minor: 0, cash_held_minor: 1000000, net_minor: -100000 },
    ] } } }));

    view = await render(await StatementPage({ params: Promise.resolve({ statement: statement().id }) }));

    // The headline says the restaurant owes the commission, not a payout.
    assert.match(view.text(), /Owed to TastyLife\s*1 000 FC/);
    assert.match(view.text(), /Cash already held\s*-10 000 FC/);
    assert.match(view.text(), /holds more cash than it is owed/);
  });

  it("review F1: the list keeps what TastyLife pays and what it is owed apart", async () => {
    apiAnswers((call) => {
      if (call.path.startsWith("/admin/statements")) {
        return { body: { data: [statement(), statement({ id: "s-2", number: "SR-2", net_minor: -100000 })], meta: {} } };
      }
      if (call.path === "/admin/cities") return { body: { data: [] } };
      return { body: { data: [], meta: {} } };
    });

    view = await render(await FinancePage({ searchParams: Promise.resolve({}) }));

    assert.match(view.text(), /Still owed:\s*23 500 FC/);
    assert.match(view.text(), /Owed to TastyLife:\s*1 000 FC/);
  });

  it("review F4: a driver's cash hand-in is sent in minor units, once per click", async () => {
    const driver = "44444444-4444-4444-4444-444444444444";
    const bad = await actions.recordCashHandIn(null, form({ driver, amount: "abc", currency: "CDF" }));
    assert.equal(bad.ok, false);
    assert.equal(apiCalls.length, 0);

    apiAnswers(() => ({ status: 201, body: { data: { driver_id: driver, held: [], entries: [] } } }));
    const done = await actions.recordCashHandIn(null, form({ driver, amount: "1 500", currency: "CDF", note: "Office" }));

    assert.equal(done.ok, true);
    assert.equal(apiCalls[0].path, `/admin/drivers/${driver}/cash/hand-ins`);
    assert.deepEqual(apiCalls[0].body, { amount_minor: 150000, currency: "CDF", note: "Office" });
    assert.ok(apiCalls[0].headers["Idempotency-Key"] ?? apiCalls[0].headers["idempotency-key"]);
  });

  it("review F11 and the portal redesign: every refund in one list, with who pays and where the money goes", async () => {
    const row = (over: Record<string, unknown>) => ({
      kind: "payment", id: "p-1", order_id: "o-1", order_reference: "TL-LATE01", customer: "Marie Kabila", reason_code: "kitchen_closed", reason: null,
      who_pays: "restaurant", payer_name: "Pizza Kin", amount_minor: 1250000, currency: "CDF", sent_to: "mpesa", status: "refunded",
      failure_reason: null, refunded_at: "2026-12-02T10:00:02+00:00", age_minutes: 38, settle_by_hand: false, mine: false, ...over,
    });
    apiAnswers(() => ({ body: { data: {
      summary: { waiting: { count: 1, yours: 1, oldest_minutes: 38 }, refunded_today: { count: 1, amount_minor: 1250000 }, restaurant_share_percent: 100, failed: 0,
        pipeline: { asked: 2, approval: 1, provider: 0, failed: 0, refunded: 1 } },
      counts: { all: 2, approval: 1, provider: 0, failed: 0, refunded: 1, refused: 0 },
      rows: [row({}), row({ kind: "request", id: "44444444-4444-4444-8444-444444444444", order_reference: "TL-WAIT01", status: "approval", who_pays: "tastylife", payer_name: null, refunded_at: null })],
    } } }));

    view = await render(await PaymentsPage({ searchParams: Promise.resolve({ filter: "approval" }) }));

    // An old link (?filter=approval) lands in the right list.
    assert.equal(apiCalls[0].path, "/admin/refunds?status=approval");
    const text = view.text();
    assert.match(text, /TL-LATE01/);
    assert.match(text, /12 500 FC/);
    assert.match(text, /Pizza Kin/);
    assert.match(text, /M-Pesa/);
    assert.match(text, /The restaurant had to close/);
    assert.match(text, /Waiting your approval/);
    assert.ok([...view.container.querySelectorAll("button")].some((b) => b.textContent === "Approve"));
    assert.ok(view.get('a[href="/downloads/refunds?status=approval"]'));
  });

  it("portal redesign: the old payments-owed-back address goes to Refunds, keeping the list", async () => {
    const OldPage = (await import("../src/app/(console)/finance/payments/page.tsx")).default;
    await assert.rejects(OldPage({ searchParams: Promise.resolve({ filter: "refund_failed" }) }), /NEXT_REDIRECT \/refunds\?filter=refund_failed/);
    await assert.rejects(OldPage({ searchParams: Promise.resolve({}) }), /NEXT_REDIRECT \/refunds$/);
  });

  it("NF-151: a refused refund can be recorded as paid back by hand; one still being tried cannot", async () => {
    const row = (over: Record<string, unknown>) => ({
      id: "33333333-3333-3333-3333-333333333333", order_id: "o-2", order_reference: "TL-REF001", provider: "simulated", status: "succeeded",
      amount_minor: 800000, currency: "CDF", late_succeeded_at: null, refund_required_at: "2026-12-02T10:00:00+00:00",
      refund_requested_at: null, refund_failure_reason: "provider_error", refunded_at: null, ...over,
    });
    // The API says which can be settled by hand (never one still being tried).
    const listed = (over: Record<string, unknown>) => ({
      kind: "payment", id: row({}).id, order_id: "o-2", order_reference: "TL-REF001", customer: null, reason_code: null, reason: null, who_pays: "tastylife",
      payer_name: null, amount_minor: 800000, currency: "CDF", sent_to: "mpesa", status: "failed", failure_reason: "provider_error", refunded_at: null,
      age_minutes: 90, settle_by_hand: true, mine: false, ...over,
    });
    apiAnswers(() => ({ body: { data: {
      summary: { waiting: { count: 0, yours: 0, oldest_minutes: null }, refunded_today: { count: 0, amount_minor: 0 }, restaurant_share_percent: null, failed: 1,
        pipeline: { asked: 0, approval: 0, provider: 1, failed: 1, refunded: 0 } },
      counts: { all: 2, approval: 0, provider: 1, failed: 1, refunded: 0, refused: 0 },
      rows: [listed({}), listed({ id: "44444444-4444-4444-4444-444444444444", order_reference: "TL-REF002", status: "provider", settle_by_hand: false })],
    } } }));

    view = await render(await PaymentsPage({ searchParams: Promise.resolve({ status: "failed" }) }));

    assert.equal([...view.container.querySelectorAll("button")].filter((b) => b.textContent === "Settle by hand").length, 1);

    resetNext();
    const empty = await actions.markRefundedByHand(null, form({ payment: row({}).id, reference: "" }));
    assert.equal(empty.ok, false);
    assert.equal(apiCalls.length, 0);

    apiAnswers(() => ({ body: { data: { id: row({}).id, status: "refunded" } } }));
    const done = await actions.markRefundedByHand(null, form({ payment: row({}).id, reference: "MPESA-REV-1" }));
    assert.equal(done.ok, true);
    assert.equal(apiCalls[0].path, `/admin/payments/${row({}).id}/refunded-by-hand`);
    assert.deepEqual(apiCalls[0].body, { reference: "MPESA-REV-1", note: null });
    assert.ok(apiCalls[0].headers["Idempotency-Key"] ?? apiCalls[0].headers["idempotency-key"]);
    assert.ok(revalidated.includes("/refunds"));
  });

  it("PR #50 review 4: totals come from the API over every statement, payouts and receivables apart", async () => {
    apiAnswers((call) => {
      if (call.path.startsWith("/admin/statements")) {
        return { body: { data: [statement()], meta: {
          owed_by_currency: [{ currency: "CDF", net_minor: 9000000 }],
          receivable_by_currency: [{ currency: "CDF", net_minor: 300000 }],
        } } };
      }
      if (call.path === "/admin/cities") return { body: { data: [] } };
      return { body: { data: [], meta: {} } };
    });

    view = await render(await FinancePage({ searchParams: Promise.resolve({}) }));

    assert.match(view.text(), /Still owed:\s*90 000 FC/);
    assert.match(view.text(), /Owed to TastyLife:\s*3 000 FC/);
  });

  it("PR #50 review 4: a carried statement says so and cannot be marked paid; the next one shows the balance", async () => {
    apiAnswers(() => ({ body: { data: { ...statement({ status: "carried_forward", net_minor: -100000 }), lines: [] } } }));
    view = await render(await StatementPage({ params: Promise.resolve({ statement: statement().id }) }));
    assert.match(view.text(), /Carried forward/);
    assert.match(view.text(), /carried to its next statement/);
    assert.doesNotMatch(view.text(), /Mark as paid/);
    await view.unmount();

    apiAnswers(() => ({ body: { data: { ...statement(), lines: [
      { kind: "adjustment", reference: "carried_forward SR-20261124-OLD001", occurred_at: "2026-12-01T03:00:00+00:00", gross_minor: 0, commission_minor: 0, adjustment_minor: -100000, net_minor: -100000 },
    ] } } }));
    view = await render(await StatementPage({ params: Promise.resolve({ statement: statement().id }) }));
    assert.match(view.text(), /Balance carried from statement SR-20261124-OLD001/);
  });

  it("says what the API refused", async () => {
    apiAnswers(() => apiError(409, "STATEMENT_ALREADY_PAID", "This statement has already been marked as paid."));
    const result = await actions.markStatementPaid(null, form({ statement: statement().id, payment_reference: "X" }));

    assert.deepEqual(result, { ok: false, message: "This statement has already been marked as paid." });
  });
});

describe("disputes (G-123)", () => {
  const dispute = {
    id: "33333333-3333-3333-3333-333333333333",
    order_id: "o-1",
    order_reference: "TL-ZZZ999",
    restaurant: "Burger Lab",
    opened_by_party: "customer",
    reason_code: "missing_items",
    reason: "Items missing",
    description: "No drink",
    status: "open",
    assigned_to: null,
    resolution_code: null,
    resolution_amount_minor: null,
    currency: "CDF",
    order_total_minor: 1200000,
    created_at: "2026-12-02T10:00:00+00:00",
    resolved_at: null,
    events: [{ action: "opened", from_status: null, to_status: "open", actor_party: "customer", actor: "Amani", note: "No drink", occurred_at: "2026-12-02T10:00:00+00:00" }],
  };

  it("shows the claim, its trail and how to resolve it", async () => {
    apiAnswers(() => ({ body: { data: dispute } }));
    view = await render(await DisputePage({ params: Promise.resolve({ dispute: dispute.id }) }));

    assert.match(view.text(), /Dispute on TL-ZZZ999/);
    assert.match(view.text(), /Amani/);
    assert.match(view.text(), /Refund the customer/);
  });

  it("resolves with an amount, and with none when no money changes hands", async () => {
    await actions.moveDispute(null, form({ dispute: dispute.id, status: "resolved", resolution_code: "refund_customer", amount: "3000", note: "" }));
    assert.deepEqual(apiCalls[0].body, { status: "resolved", resolution_code: "refund_customer", resolution_amount_minor: 300000, note: null });

    await actions.moveDispute(null, form({ dispute: dispute.id, status: "resolved", resolution_code: "no_action", amount: "3000" }));
    assert.equal((apiCalls[1].body as { resolution_amount_minor: number | null }).resolution_amount_minor, null);
  });

  it("shows earlier reports, the money already given back and the handover code beside a repeat complaint (QA D1, D7)", async () => {
    apiAnswers((call) => {
      if (call.path.startsWith("/admin/orders/")) {
        return { body: { data: { deliveries: [{ id: "d-1", stage: "delivered", stage_label: "Delivered", driver: "Joe", proof: null, code_confirmed_at: "2026-12-02T09:30:00+00:00" }] } } };
      }
      return {
        body: {
          data: {
            ...dispute,
            reason_code: "not_delivered",
            reason: "Never delivered",
            repeat_complaint: true,
            given_back_minor: 500000,
            refundable_minor: 700000,
            payment_method: "cash",
            other_disputes: [{
              id: "44444444-4444-4444-4444-444444444444", opened_by_party: "customer", reason_code: "missing_items", reason: "Items missing",
              description: "No drink", status: "resolved", resolution_code: "refund_customer", resolution_amount_minor: 500000,
              settled_automatically: false, created_at: "2026-12-02T09:40:00+00:00", resolved_at: "2026-12-02T09:50:00+00:00",
            }],
          },
        },
      };
    });
    view = await render(await DisputePage({ params: Promise.resolve({ dispute: dispute.id }) }));

    assert.match(view.text(), /Repeat complaint/);
    assert.match(view.get('[data-testid="given-back"]').textContent ?? "", /5[\s\u202f\u00a0]000 FC/);
    assert.ok(view.get('[data-testid="other-disputes"] a[href="/disputes/44444444-4444-4444-4444-444444444444"]'));
    assert.match(view.get('[data-testid="handover-code"]').textContent ?? "", /handover code/i);
    assert.match(view.text(), /paid in cash/i);
  });

  it("refuses to reject without a reason (QA D12)", async () => {
    const result = await actions.moveDispute(null, form({ dispute: dispute.id, status: "rejected", note: "" }));
    assert.equal(result.ok, false);
    assert.equal(apiCalls.length, 0);
  });

  it("keeps a note internal unless the restaurant may read it (review L5)", async () => {
    await actions.commentOnDispute(null, form({ dispute: dispute.id, note: "Flagged for refund abuse" }));
    assert.deepEqual(apiCalls[0].body, { note: "Flagged for refund abuse", internal: true });

    await actions.commentOnDispute(null, form({ dispute: dispute.id, note: "Please check the receipt", visible_to_restaurant: "on" }));
    assert.deepEqual(apiCalls[1].body, { note: "Please check the receipt", internal: false });
  });

  it("marks internal notes in the trail", async () => {
    apiAnswers(() => ({ body: { data: { ...dispute, events: [
      ...dispute.events,
      { action: "commented", from_status: null, to_status: null, actor_party: "admin", actor: "Ops", note: "Refund abuse?", internal: true, occurred_at: "2026-12-02T11:00:00+00:00" },
    ] } } }));
    view = await render(await DisputePage({ params: Promise.resolve({ dispute: dispute.id }) }));

    assert.match(view.text(), /Refund abuse\?\s*\(Internal\)/);
    assert.match(view.text(), /The restaurant may read this note/);
  });
});

describe("support (G-129)", () => {
  it("flags a case that missed its target", async () => {
    apiAnswers((call) => {
      if (call.path.startsWith("/admin/support/cases")) {
        return { body: { data: [{
          id: "c-1", reference: "SC-ABCD1234", source: "driver_help", topic_code: "driver_stuck", message: "Gate locked",
          priority: "urgent", status: "open", team: "Operations", team_code: "operations", assignee: null, requester: "Patrick",
          order_id: null, order_reference: "TL-1", opened_at: "2026-12-03T09:00:00+00:00", respond_by: "2026-12-03T09:05:00+00:00",
          resolve_by: "2026-12-03T10:00:00+00:00", first_response_at: null, resolved_at: null, response_breached: true,
          resolution_breached: false, resolution_code: null,
        }], meta: {} } };
      }
      if (call.path === "/admin/support/teams") return { body: { data: { teams: [], targets: [{ priority: "urgent", response_minutes: 5, resolution_minutes: 60 }] } } };
      return { body: { data: [] } };
    });

    view = await render(await SupportPage({ searchParams: Promise.resolve({}) }));

    assert.match(view.text(), /SC-ABCD1234/);
    assert.match(view.text(), /Target missed/);
    assert.match(view.text(), /Urgent/);
  });

  it("refuses targets with a missing value before calling the API", async () => {
    const result = await actions.saveTargets(null, form({ urgent_response: "5" }));
    assert.equal(result.ok, false);
    assert.equal(apiCalls.length, 0);
  });
});

describe("cities and rates (G-117, G-122)", () => {
  it("shows each city's currency, districts and the current rate", async () => {
    apiAnswers((call) => {
      if (call.path === "/admin/cities") {
        return { body: { data: [{
          id: "k-1", code: "kinshasa", name: "Kinshasa", country_code: "CD", timezone: "Africa/Kinshasa", currency: "CDF",
          support: { phone: "+243897005500", email: "support@tastylife.cd", whatsapp: null }, active: true, is_default: true,
          districts: [{ id: "d-1", code: "gombe", name: "Gombe", active: true }], zones: [], restaurants: 3, drivers: 7,
        }] } };
      }
      return { body: { data: { currencies: ["CDF", "USD"], current: [{ base_currency: "USD", quote_currency: "CDF", rate: "2850.00000000" }], history: [] } } };
    });

    view = await render(await CitiesPage());

    assert.match(view.text(), /KinshasaDefault city/);
    assert.match(view.text(), /FC · Africa\/Kinshasa/);
    assert.match(view.text(), /Gombe/);
    assert.match(view.text(), /1 USD = 2850\.00000000 CDF/);
    assert.match(view.text(), /Default city/);
  });

  it("records a rate typed with a comma", async () => {
    await actions.recordRate(null, form({ base_currency: "USD", quote_currency: "CDF", rate: "2850,5" }));
    assert.deepEqual(apiCalls[0].body, { base_currency: "USD", quote_currency: "CDF", rate: "2850.5", note: null });
  });
});

describe("codes shown to customers in the app (G-127, plans A2, F4), all made on Vouchers (S21)", () => {
  let VouchersPage: typeof import("../src/app/(console)/vouchers/page.tsx").default;
  let GrowthPage: typeof import("../src/app/(console)/growth/page.tsx").default;
  let advanced: typeof import("../src/lib/advanced-actions.ts");
  const CUSTOMER = "11111111-2222-3333-4444-555555555555";

  before(async () => {
    VouchersPage = (await import("../src/app/(console)/vouchers/page.tsx")).default;
    GrowthPage = (await import("../src/app/(console)/growth/page.tsx")).default;
    advanced = await import("../src/lib/advanced-actions.ts");
  });

  const code = (over: Record<string, unknown> = {}) => ({
    id: "c0de0000-0000-0000-0000-000000000001", code: "RENTREE", kind: "percent", percent_bps: 1500, amount_minor: 0, currency: "CDF",
    min_subtotal_minor: 0, max_discount_minor: null, starts_at: "2026-12-01T00:00:00+00:00", ends_at: null, max_uses_total: null,
    max_uses_per_customer: 1, uses_count: 0, first_order_only: false, max_previous_orders: null, lapsed_days: null,
    budget_minor: null, spent_minor: 0, budget_left_minor: null, funded_by: "platform", restaurant_share_bps: 0,
    restaurant: null, city: null, active: true, advertised: false, customer: null,
    ...over,
  });

  function vouchersApi(codes: unknown[]) {
    return (call: { path: string }) => {
      if (call.path.startsWith("/admin/vouchers/batches")) return { body: { data: [], meta: { page: 1, per_page: 25, total: 0 } } };
      if (call.path.startsWith("/admin/vouchers")) return { body: { data: codes, meta: { page: 1, per_page: 25, total: codes.length } } };
      if (call.path.startsWith("/admin/cities")) return { body: { data: [] } };
      return { body: { data: [], meta: { page: 1, per_page: 50, total: 0 } } };
    };
  }

  const sent = (index: number) => apiCalls[index].body as Record<string, unknown>;

  it("shows which codes customers see and which belong to one customer, and fills the customer from the link", async () => {
    apiAnswers(vouchersApi([
      code(),
      code({ id: "c0de0000-0000-0000-0000-000000000002", code: "NOEL", advertised: true }),
      code({ id: "c0de0000-0000-0000-0000-000000000003", code: "SORRY", customer: { id: CUSTOMER, name: "Didier Mbuyi" } }),
    ]));
    view = await render(await VouchersPage({ searchParams: Promise.resolve({ customer: CUSTOMER }) }));

    assert.match(view.text(), /Shown to customers/);
    assert.match(view.text(), /For Didier Mbuyi only/);
    // Codes for everyone can be switched; a customer's own code is never shown to all.
    const switches = view.container.querySelectorAll('input[name="advertised"][type="hidden"]');
    assert.deepEqual([...switches].map((input) => input.getAttribute("value")), ["1", "0"]);
    assert.equal((view.get('input[name="customer_id"]') as HTMLInputElement).value, CUSTOMER);
    // A new code is not shown unless the box is ticked.
    assert.equal((view.get('input[type="checkbox"][name="advertised"]') as HTMLInputElement).checked, false);
    assert.match(view.text(), /Show to customers in the app/);
  });

  it("ignores a customer in the link that is not an id", async () => {
    apiAnswers(vouchersApi([]));
    view = await render(await VouchersPage({ searchParams: Promise.resolve({ customer: "<script>" }) }));

    assert.equal((view.get('input[name="customer_id"]') as HTMLInputElement).value, "");
  });

  it("no longer makes codes on Growth, and sends an old link for one customer to Vouchers", async () => {
    apiAnswers(() => ({ body: { data: [], meta: { page: 1, per_page: 50, total: 0 } } }));
    view = await render(await GrowthPage({ searchParams: Promise.resolve({}) }));
    assert.equal(view.container.querySelector('input[name="code"]'), null);
    assert.ok(view.get('a[href="/vouchers"]'));
    await view.unmount();
    view = null;

    const { redirectOf } = await import("./support/next.ts");
    assert.equal(await redirectOf(() => GrowthPage({ searchParams: Promise.resolve({ customer: CUSTOMER }) })), `/vouchers?customer=${CUSTOMER}#new-code`);
  });

  it("sends whether a new code is shown to customers and who it is for, and refuses a customer that is not an id", async () => {
    const fields = { code: "SORRY", kind: "fixed", amount: "500", currency: "CDF", max_uses_per_customer: "1" };

    const wrong = await advanced.createVoucher(null, form({ ...fields, customer_id: "Didier" }));
    assert.equal(wrong.ok, false);
    // One customer's code shown to everyone: refused before anything is sent.
    const both = await advanced.createVoucher(null, form({ ...fields, customer_id: CUSTOMER, advertised: "on" }));
    assert.equal(both.ok, false);
    assert.match(both.message, /cannot be shown to every customer/);
    assert.equal(apiCalls.length, 0);

    apiAnswers(() => ({ status: 201, body: { data: code() } }));
    await advanced.createVoucher(null, form({ ...fields, customer_id: CUSTOMER }));
    await advanced.createVoucher(null, form({ ...fields, code: "NOEL", advertised: "on" }));

    assert.equal(apiCalls[0].path, "/admin/vouchers");
    assert.deepEqual({ advertised: sent(0).advertised, customer_id: sent(0).customer_id }, { advertised: false, customer_id: CUSTOMER });
    assert.deepEqual({ advertised: sent(1).advertised, customer_id: sent(1).customer_id }, { advertised: true, customer_id: null });
  });

  it("shows a code to customers, or stops", async () => {
    apiAnswers(() => ({ body: { data: code({ advertised: true }) } }));
    const done = await actions.advertiseDiscountCode(null, form({ code: "c0de0000-0000-0000-0000-000000000001", advertised: "1" }));
    await actions.advertiseDiscountCode(null, form({ code: "c0de0000-0000-0000-0000-000000000001", advertised: "0" }));

    assert.equal(done.ok, true);
    assert.equal(apiCalls[0].path, "/admin/discount-codes/c0de0000-0000-0000-0000-000000000001");
    assert.deepEqual(apiCalls[0].body, { advertised: true });
    assert.deepEqual(apiCalls[1].body, { advertised: false });
    assert.ok(revalidated.includes("/vouchers"));
  });
});
