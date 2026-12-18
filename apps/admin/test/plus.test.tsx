/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, resetNext, revalidated } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/** TastyLife Plus and the points rules (docs/ops/tastylife-plus.md). */
type Page<P> = (props: P) => Promise<React.ReactElement>;

let PlusPage: Page<Record<string, never>>;
let MembersPage: Page<{ searchParams?: Promise<{ status?: string; customer?: string }> }>;
let PointsPage: Page<Record<string, never>>;
let actions: typeof import("../src/lib/plus-actions.ts");

before(async () => {
  PlusPage = (await import("../src/app/(console)/plus/page.tsx")).default as unknown as Page<Record<string, never>>;
  MembersPage = (await import("../src/app/(console)/plus/members/page.tsx")).default as unknown as typeof MembersPage;
  PointsPage = (await import("../src/app/(console)/points-rules/page.tsx")).default as unknown as Page<Record<string, never>>;
  actions = await import("../src/lib/plus-actions.ts");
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

const PLAN = {
  id: "11111111-1111-4111-8111-111111111111",
  code: "monthly",
  name_en: "Plus monthly",
  name_fr: "Plus mensuel",
  description_en: null,
  description_fr: null,
  price_minor: 1500000,
  currency: "CDF",
  period_days: 30,
  benefits: {
    free_delivery: { enabled: true, min_order_minor: 1000000, city_ids: [], zone_ids: [], max_per_month: 8, waive: { delivery: true, small_order: false, busy: true } },
    points_multiplier_percent: null,
    other_perks: false,
    perks_en: null,
    perks_fr: null,
  },
  active: true,
  sort: 0,
  live_members: 3,
};

const RULES = {
  enabled: true,
  points_per_1000_fc: 10,
  point_value_centimes: 100,
  plus_multiplier_percent: 200,
  expiry_months: 0,
  expiry_warning_days: 30,
  caps: { max_points_per_order: 0, max_share_of_food_percent: 100, max_earned_per_order: 0 },
  redeem: { quick_points: [500, 1000], free_delivery_voucher: { enabled: false, points: 1500, valid_days: 30 } },
};

function form(fields: [string, string][]): FormData {
  const data = new FormData();
  for (const [key, value] of fields) data.append(key, value);
  return data;
}

describe("TastyLife Plus page", () => {
  it("shows the plans with their benefits, and says paying is coming soon without a provider", async () => {
    apiAnswers((call) => {
      if (call.path.startsWith("/admin/plus/plans")) return { body: { data: [PLAN] } };
      if (call.path.startsWith("/admin/plus/settings")) return { body: { data: { payments_enabled: false, reminder_days: 3, renewal_grace_days: 3, payment_wait_minutes: 30, provider_connected: false } } };
      if (call.path.startsWith("/admin/zones")) return { body: { data: { zones: [] } } };
      return { body: { data: [] } };
    });
    view = await render(await PlusPage({}));
    const text = view.text();

    assert.match(text, /Plus monthly/);
    assert.match(text, /3 members now/);
    assert.match(text, /No payment provider connected/);
    assert.match(text, /Coming soon/);
    assert.equal((view.get('[data-card] input[name="waive_busy"]') as HTMLInputElement).checked, true);
    assert.equal((view.get('[data-card] input[name="max_per_month"]') as HTMLInputElement).value, "8");
    assert.equal((view.get('input[name="payments_enabled"]') as HTMLInputElement).checked, false);
  });

  it("sends a plan with prices in centimes and the fee parts it waives", async () => {
    const result = await actions.createPlusPlan(null, form([
      ["code", "Yearly"], ["name_en", "Plus yearly"], ["name_fr", "Plus annuel"], ["price", "150 000"], ["currency", "CDF"], ["period_days", "365"],
      ["free_delivery", "on"], ["min_order", "10000"], ["max_per_month", "0"], ["waive_delivery", "on"], ["waive_small_order", "on"], ["active", "on"],
    ]));

    assert.ok(result.ok, result.message);
    const call = apiCalls[apiCalls.length - 1];
    assert.equal(call.path, "/admin/plus/plans");
    const body = call.body as { code: string; price_minor: number; benefits: { free_delivery: { min_order_minor: number; waive: Record<string, boolean> } } };
    assert.equal(body.code, "yearly");
    assert.equal(body.price_minor, 15000000);
    assert.equal(body.benefits.free_delivery.min_order_minor, 1000000);
    assert.deepEqual(body.benefits.free_delivery.waive, { delivery: true, small_order: true, busy: false });
    assert.match(String(call.headers["Idempotency-Key"] ?? call.headers["idempotency-key"]), /^[0-9a-f]{64}$/);
    assert.ok(revalidated.includes("/plus"));
  });

  it("refuses a price it cannot read before asking the API", async () => {
    const before = apiCalls.length;
    const result = await actions.createPlusPlan(null, form([["code", "x1"], ["name_en", "A"], ["name_fr", "B"], ["price", "lots"], ["period_days", "30"]]));
    assert.equal(result.ok, false);
    assert.equal(apiCalls.length, before);
  });
});

describe("Plus members", () => {
  it("lists members and gives Plus to a customer found by phone number", async () => {
    apiAnswers((call) => {
      if (call.path.startsWith("/admin/plus/subscribers")) {
        return { body: { data: [{ id: "22222222-2222-4222-8222-222222222222", customer: { id: "33333333-3333-4333-8333-333333333333", name: "Amani K." }, plan: { id: PLAN.id, name: "Plus monthly", code: "monthly" }, status: "active", live: true, source: "trial", starts_at: null, ends_at: "2026-12-30T10:00:00Z", cancelled: false, end_reason: null, price_minor: 0, currency: "CDF", note: null, created_at: "2026-12-01T10:00:00Z" }], meta: { page: 1, per_page: 50, total: 1, counts: { live: 1, pending: 0 } } } };
      }
      return { body: { data: [PLAN] } };
    });
    view = await render(await MembersPage({ searchParams: Promise.resolve({}) }));
    assert.match(view.text(), /Amani K\./);
    assert.match(view.text(), /Trial/);
    assert.ok(view.get('input[name="subscription"][value="22222222-2222-4222-8222-222222222222"]'));

    apiAnswers(() => ({ status: 201, body: { data: {} } }));
    const result = await actions.grantPlus(null, form([["customer", "+243812345678"], ["plan_id", PLAN.id], ["source", "gift"], ["ends_at", "2027-01-10T12:00"]]));
    assert.ok(result.ok, result.message);
    const body = apiCalls[apiCalls.length - 1].body as Record<string, unknown>;
    assert.equal(body.phone, "+243812345678");
    assert.equal(body.customer_id, undefined);
    assert.equal(body.source, "gift");
    // Kinshasa is UTC+1.
    assert.equal(body.ends_at, "2027-01-10T11:00:00.000Z");
  });

  it("shows the API's refusal beside the button", async () => {
    apiAnswers(() => apiError(422, "VALIDATION_FAILED", "Invalid.", { fields: { customer_id: ["This customer already has TastyLife Plus. Extend it instead."] } }));
    const result = await actions.grantPlus(null, form([["customer", "33333333-3333-4333-8333-333333333333"], ["plan_id", PLAN.id], ["source", "trial"], ["ends_at", "2027-01-10T12:00"]]));
    assert.equal(result.ok, false);
    assert.match(result.message, /already has TastyLife Plus|Invalid/);
  });
});

describe("Points rules", () => {
  it("shows the rules and the tiers on one page", async () => {
    apiAnswers((call) => (call.path.startsWith("/admin/loyalty-programme")
      ? { body: { data: RULES } }
      : { body: { data: [{ id: "44444444-4444-4444-8444-444444444444", code: "gold", name_en: "Gold", name_fr: "Or", min_points: 5000, earn_multiplier_percent: 150 }] } }));
    view = await render(await PointsPage({}));

    assert.equal((view.get('input[name="points_per_1000_fc"]') as HTMLInputElement).value, "10");
    assert.equal((view.get('input[name="quick_points"]') as HTMLInputElement).value, "500, 1000");
    assert.ok(view.get('input[name="tier"][value="44444444-4444-4444-8444-444444444444"]'));
  });

  it("sends the whole form, the quick choices as a list and the point value in centimes", async () => {
    const result = await actions.savePointsRules(null, form([
      ["enabled", "on"], ["points_per_1000_fc", "20"], ["point_value", "2"], ["plus_multiplier_percent", "300"], ["expiry_months", "12"],
      ["expiry_warning_days", "30"], ["max_points_per_order", "0"], ["max_share_of_food_percent", "50"], ["max_earned_per_order", "0"],
      ["quick_points", "200, 400 800"], ["voucher_enabled", "on"], ["voucher_points", "1500"], ["voucher_days", "30"],
    ]));

    assert.ok(result.ok, result.message);
    const body = apiCalls[apiCalls.length - 1].body as { point_value_centimes: number; redeem: { quick_points: number[]; free_delivery_voucher: { enabled: boolean } }; caps: { max_share_of_food_percent: number } };
    assert.equal(body.point_value_centimes, 200);
    assert.deepEqual(body.redeem.quick_points, [200, 400, 800]);
    assert.equal(body.redeem.free_delivery_voucher.enabled, true);
    assert.equal(body.caps.max_share_of_food_percent, 50);
    assert.ok(revalidated.includes("/points-rules"));
  });
});
