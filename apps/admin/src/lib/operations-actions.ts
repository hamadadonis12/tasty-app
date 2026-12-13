"use server";

import { createHash } from "node:crypto";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";
import type { MessageKey } from "./i18n/messages";
import { cashLimitRule } from "./cash-limit-rule";
import { proofPhotoRule } from "./proof-photo-rule";

/**
 * Changes for cities, catalogue, money, disputes, growth and support
 * (audits G-117, G-111, G-122, G-110, G-123, G-127, G-129).
 *
 * Same contract as actions.ts: server actions, so the token stays on the
 * server; each returns a message rather than throwing, and a write that could
 * be repeated by a double click carries a duplicate-protection key.
 */
export type OperationResult = { ok: boolean; message: string };

const text = (form: FormData, name: string): string => String(form.get(name) ?? "").trim();
const optional = (form: FormData, name: string): string | null => text(form, name) || null;
const whole = (form: FormData, name: string): number | null => {
  const raw = text(form, name);
  if (raw === "") return null;
  const n = Number(raw);
  return Number.isFinite(n) ? Math.round(n) : null;
};
/** "12.50" typed by a person, as minor units (two decimals for both currencies). */
const minor = (form: FormData, name: string): number | null => {
  const raw = text(form, name).replace(/\s/g, "").replace(",", ".");
  if (raw === "" || !/^-?\d+(\.\d{1,2})?$/.test(raw)) return null;
  return Math.round(Number(raw) * 100);
};
const uuid = (value: string): boolean => /^[0-9a-f-]{36}$/i.test(value);

function keyFor(path: string, body: unknown): string {
  const window = Math.floor(Date.now() / 120_000);
  return createHash("sha256").update(`${path}|${JSON.stringify(body)}|${window}`).digest("hex").slice(0, 64);
}

async function send(
  path: string,
  method: string,
  body: unknown,
  success: MessageKey,
  revalidate: string[],
  idempotent = false,
): Promise<OperationResult> {
  const t = await getT();

  try {
    await api(path, { method, body, ...(idempotent ? { idempotencyKey: keyFor(path, body) } : {}) });
  } catch (error) {
    if (error instanceof ApiError) {
      const fields = Object.values(error.fieldErrors).flat();
      return { ok: false, message: fields.length > 0 ? fields.join(" ") : error.message };
    }

    return { ok: false, message: t("ops.failed") };
  }

  for (const path of revalidate) revalidatePath(path);

  return { ok: true, message: t(success) };
}

async function refuse(key: MessageKey): Promise<OperationResult> {
  return { ok: false, message: (await getT())(key) };
}

// --- Cities and rates ---------------------------------------------------------

export async function createCity(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  return send("/admin/cities", "POST", {
    code: text(form, "code"),
    name: text(form, "name"),
    country_code: text(form, "country_code").toUpperCase(),
    timezone: text(form, "timezone"),
    currency: text(form, "currency"),
    support_phone: optional(form, "support_phone"),
    support_email: optional(form, "support_email"),
  }, "ops.saved", ["/cities"]);
}

export async function updateCity(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "city");
  if (!uuid(id)) return refuse("ops.failed");
  // Driver cash limit (enterprise gaps B2): an amount that cannot be read
  // is refused here rather than sent as "no limit".
  const cash = cashLimitRule(form);
  if (cash.invalid) return refuse("cities.cashLimit.invalid");

  return send(`/admin/cities/${id}`, "PATCH", {
    support_phone: optional(form, "support_phone"),
    support_email: optional(form, "support_email"),
    support_whatsapp: optional(form, "support_whatsapp"),
    active: form.get("active") === "on",
    ...proofPhotoRule(form),
    ...cash.fields,
  }, "ops.saved", ["/cities", "/finance"]);
}

export async function addDistrict(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "city");
  if (!uuid(id)) return refuse("ops.failed");

  return send(`/admin/cities/${id}/districts`, "POST", { name: text(form, "name") }, "ops.saved", ["/cities"]);
}

export async function recordRate(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  return send("/admin/exchange-rates", "POST", {
    base_currency: text(form, "base_currency"),
    quote_currency: text(form, "quote_currency"),
    rate: text(form, "rate").replace(",", "."),
    note: optional(form, "note"),
  }, "ops.rateSaved", ["/cities"], true);
}

// --- Catalogue and ratings ----------------------------------------------------

export async function addCatalogueEntry(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const list = text(form, "list");
  if (list !== "cuisines" && list !== "tags") return refuse("ops.failed");

  return send(`/admin/catalogue/${list}`, "POST", { name_en: text(form, "name_en"), name_fr: text(form, "name_fr") }, "ops.saved", ["/catalogue"]);
}

export async function toggleCatalogueEntry(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const list = text(form, "list");
  const id = text(form, "id");
  if ((list !== "cuisines" && list !== "tags") || !uuid(id)) return refuse("ops.failed");

  return send(`/admin/catalogue/${list}/${id}`, "PATCH", { active: text(form, "active") === "1" }, "ops.saved", ["/catalogue"]);
}

export async function moderateRating(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "rating");
  if (!uuid(id)) return refuse("ops.failed");
  const status = text(form, "status");

  return send(`/admin/ratings/${id}/moderation`, "POST", {
    status,
    moderation_code: status === "hidden" ? text(form, "moderation_code") : null,
  }, "ops.saved", ["/catalogue"]);
}

// --- Money --------------------------------------------------------------------

export async function addCommissionRule(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "restaurant");
  const percent = Number(text(form, "percent").replace(",", "."));
  const fixed = minor(form, "fixed") ?? 0;
  if (!uuid(id) || !Number.isFinite(percent)) return refuse("ops.checkFields");

  return send(`/admin/restaurants/${id}/commission`, "POST", {
    percent_bps: Math.round(percent * 100),
    fixed_minor: fixed,
    currency: text(form, "currency"),
    effective_from: text(form, "effective_from"),
    note: optional(form, "note"),
  }, "ops.saved", ["/finance"], true);
}

export async function generateStatements(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  return send("/admin/statements/generate", "POST", {
    city_id: text(form, "city"),
    from: text(form, "from"),
    to: text(form, "to"),
  }, "ops.generated", ["/finance"], true);
}

export async function markStatementPaid(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "statement");
  if (!uuid(id)) return refuse("ops.failed");
  if (text(form, "payment_reference") === "") return refuse("ops.referenceNeeded");

  return send(`/admin/statements/${id}/paid`, "POST", {
    payment_reference: text(form, "payment_reference"),
    note: optional(form, "note"),
  }, "ops.markedPaid", ["/finance", `/finance/${id}`], true);
}

/** The customer was paid back outside TastyLife: recorded so no automatic refund pays again (NF-151). */
export async function markRefundedByHand(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "payment");
  if (!uuid(id)) return refuse("ops.failed");
  if (text(form, "reference") === "") return refuse("ops.referenceNeeded");

  return send(`/admin/payments/${id}/refunded-by-hand`, "POST", {
    reference: text(form, "reference"),
    note: optional(form, "note"),
  }, "ops.markedRefundedByHand", ["/finance/payments"], true);
}

export async function addAdjustment(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const amount = minor(form, "amount");
  if (amount === null || amount === 0) return refuse("ops.checkFields");

  return send("/admin/adjustments", "POST", {
    party_type: text(form, "party_type"),
    party_id: text(form, "party_id"),
    amount_minor: amount,
    currency: text(form, "currency"),
    reason_code: text(form, "reason_code"),
    note: text(form, "note"),
  }, "ops.saved", ["/finance"], true);
}

/** Cash a driver gave an administrator (review F4). Never more than they hold; the API refuses that. */
export async function recordCashHandIn(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const driver = text(form, "driver");
  const amount = minor(form, "amount");
  if (!uuid(driver)) return refuse("ops.failed");
  if (amount === null || amount <= 0) return refuse("ops.checkFields");

  return send(`/admin/drivers/${driver}/cash/hand-ins`, "POST", {
    amount_minor: amount,
    currency: text(form, "currency"),
    note: optional(form, "note"),
  }, "ops.handInRecorded", [`/drivers/${driver}`], true);
}

export async function runReconciliation(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  return send("/admin/reconciliation", "POST", { city_id: text(form, "city"), date: text(form, "date") }, "ops.generated", ["/finance"]);
}

// --- Disputes -----------------------------------------------------------------

export async function moveDispute(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "dispute");
  if (!uuid(id)) return refuse("ops.failed");
  const status = text(form, "status");
  const resolution = optional(form, "resolution_code");
  // The restaurant or customer is owed a reason (QA D12); the API refuses it too.
  if (status === "rejected" && text(form, "note").length === 0) return refuse("ops.rejectNeedsNote");

  return send(`/admin/disputes/${id}/status`, "POST", {
    status,
    resolution_code: status === "resolved" ? resolution : null,
    resolution_amount_minor: status === "resolved" && resolution !== "no_action" ? minor(form, "amount") : null,
    note: optional(form, "note"),
  }, "ops.saved", ["/disputes", `/disputes/${id}`], true);
}

export async function commentOnDispute(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "dispute");
  if (!uuid(id)) return refuse("ops.failed");

  // Internal unless ticked: the restaurant never sees internal notes (review L5).
  return send(
    `/admin/disputes/${id}/comments`,
    "POST",
    { note: text(form, "note"), internal: form.get("visible_to_restaurant") !== "on" },
    "ops.saved",
    [`/disputes/${id}`],
  );
}

// --- Growth -------------------------------------------------------------------

/**
 * A new discount code. `advertised` shows it to every customer in the app
 * (their "My codes", plan A2, and the restaurant's offers, plan F4); off
 * unless ticked. `customer_id` gives it to that one customer only, and such
 * a code is never advertised.
 */
export async function createDiscountCode(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const kind = text(form, "kind");
  const percent = Number(text(form, "percent").replace(",", "."));
  const customer = text(form, "customer_id");
  if (customer !== "" && !uuid(customer)) return refuse("ops.customerIdInvalid");
  const advertised = form.get("advertised") === "on";
  if (customer !== "" && advertised) return refuse("ops.advertisedForOneCustomer");

  return send("/admin/discount-codes", "POST", {
    code: text(form, "code"),
    kind,
    percent_bps: kind === "percent" && Number.isFinite(percent) ? Math.round(percent * 100) : null,
    amount_minor: kind === "fixed" ? minor(form, "amount") : null,
    currency: text(form, "currency"),
    min_subtotal_minor: minor(form, "min_subtotal") ?? 0,
    max_discount_minor: minor(form, "max_discount"),
    starts_at: text(form, "starts_at") || new Date().toISOString(),
    ends_at: optional(form, "ends_at"),
    max_uses_total: whole(form, "max_uses_total"),
    max_uses_per_customer: whole(form, "max_uses_per_customer") ?? 1,
    first_order_only: form.get("first_order_only") === "on",
    advertised,
    customer_id: customer === "" ? null : customer,
  }, "ops.saved", ["/growth"], true);
}

export async function toggleDiscountCode(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "code");
  if (!uuid(id)) return refuse("ops.failed");

  return send(`/admin/discount-codes/${id}`, "PATCH", { active: text(form, "active") === "1" }, "ops.saved", ["/growth"]);
}

/** Show a code to every customer in the app, or stop (plans A2, F4). */
export async function advertiseDiscountCode(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "code");
  if (!uuid(id)) return refuse("ops.failed");

  return send(`/admin/discount-codes/${id}`, "PATCH", { advertised: text(form, "advertised") === "1" }, "ops.saved", ["/growth"]);
}

export async function updateTier(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "tier");
  if (!uuid(id)) return refuse("ops.failed");

  return send(`/admin/loyalty-tiers/${id}`, "PATCH", {
    name_en: text(form, "name_en"),
    name_fr: text(form, "name_fr"),
    min_points: whole(form, "min_points"),
    earn_multiplier_percent: whole(form, "earn_multiplier_percent"),
  }, "ops.saved", ["/growth"]);
}

// --- Support ------------------------------------------------------------------

export async function actOnCase(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "case");
  if (!uuid(id)) return refuse("ops.failed");

  return send(`/admin/support/cases/${id}/actions`, "POST", {
    action: text(form, "action"),
    team: optional(form, "team"),
    assignee_id: optional(form, "assignee_id"),
    resolution_code: optional(form, "resolution_code"),
    note: optional(form, "note"),
  }, "ops.saved", ["/support", `/support/${id}`]);
}

export async function saveTargets(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const targets = ["urgent", "high", "normal", "low"].map((priority) => ({
    priority,
    response_minutes: whole(form, `${priority}_response`),
    resolution_minutes: whole(form, `${priority}_resolution`),
  }));
  if (targets.some((t) => t.response_minutes === null || t.resolution_minutes === null)) return refuse("ops.checkFields");

  return send("/admin/support/targets", "PUT", { targets }, "ops.saved", ["/support"]);
}

export async function saveArticle(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "article");
  const body = {
    slug: text(form, "slug"),
    category: text(form, "category"),
    title_en: text(form, "title_en"),
    title_fr: text(form, "title_fr"),
    body_en: text(form, "body_en"),
    body_fr: text(form, "body_fr"),
    published: form.get("published") === "on",
  };

  return uuid(id)
    ? send(`/admin/help-articles/${id}`, "PATCH", body, "ops.saved", ["/support"])
    : send("/admin/help-articles", "POST", body, "ops.saved", ["/support"]);
}

// --- Help from the order: automatic resolution (package "After ordering") ------

const PROBLEM_REASONS = ["missing_items", "wrong_items", "quality", "late_delivery", "overcharged", "not_delivered"] as const;

/** Francs typed by a person, as centimes; null when it is not a whole amount. */
const francs = (form: FormData, name: string): number | null => {
  const raw = text(form, name).replace(/\s/g, "");
  if (raw === "" || !/^\d+$/.test(raw)) return null;
  return Number(raw) * 100;
};

/**
 * The automatic resolution rules: the switch, the limits per customer, the
 * fraud checks and one rule per kind of problem. The API keeps the change on
 * the audit trail with what the rules were before.
 */
export async function saveAutoResolution(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const reasons: Record<string, unknown> = {};
  for (const code of PROBLEM_REASONS) {
    if (form.get(`${code}.present`) !== "1") continue;
    const max = francs(form, `${code}.max_francs`);
    if (max === null) return refuse("help.badAmount");
    reasons[code] = {
      enabled: form.get(`${code}.enabled`) === "on",
      max_centimes: max,
      outcome: text(form, `${code}.outcome`) === "refund" ? "refund" : "points",
      charge_restaurant: form.get(`${code}.charge_restaurant`) === "on",
      photo_required: form.get(`${code}.photo_required`) === "on",
    };
  }

  const daily = francs(form, "daily_francs_per_customer");
  const numbers = {
    daily_count_per_customer: whole(form, "daily_count_per_customer"),
    max_claims_30_days: whole(form, "max_claims_30_days"),
    min_delivered_orders: whole(form, "min_delivered_orders"),
    within_hours: whole(form, "within_hours"),
  };
  if (daily === null || Object.values(numbers).some((n) => n === null)) return refuse("help.badAmount");

  return send(
    "/admin/support/auto-resolution",
    "PUT",
    { enabled: form.get("enabled") === "on", daily_centimes_per_customer: daily, ...numbers, reasons },
    "ops.saved",
    ["/disputes/auto-resolution"],
  );
}
