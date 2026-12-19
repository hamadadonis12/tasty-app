"use server";

import { createHash, randomUUID } from "node:crypto";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";
import type { MessageKey } from "./i18n/messages";
import { fromKinshasaInput } from "./kinshasa-time";
import { moreLanguages } from "@/lib/more-languages";

/**
 * Changes on the TastyLife Plus and Points rules pages
 * (docs/ops/tastylife-plus.md). Server actions, so the token stays on the
 * server; each answers a sentence to show beside its button. A form that
 * could be sent twice by a double click carries a duplicate-protection key.
 */
export type PlusResult = { ok: boolean; message: string };

const text = (form: FormData, name: string): string => String(form.get(name) ?? "").trim();
const on = (form: FormData, name: string): boolean => form.get(name) === "on" || form.get(name) === "true";
const uuid = (value: string): boolean => /^[0-9a-f-]{36}$/i.test(value);

/** A whole number typed by a person, or null when it is not one. */
function whole(form: FormData, name: string): number | null {
  const raw = text(form, name).replace(/\s/g, "");
  if (!/^\d+$/.test(raw)) return null;
  return Number(raw);
}

/** Francs typed by a person ("15 000" or "15000,50"), as centimes. */
function centimes(form: FormData, name: string): number | null {
  const raw = text(form, name).replace(/\s/g, "").replace(",", ".");
  if (!/^\d+(\.\d{1,2})?$/.test(raw)) return null;
  return Math.round(Number(raw) * 100);
}

function keyFor(form: FormData, path: string, body: unknown): string {
  const sent = text(form, "form_id");
  const action = /^[A-Za-z0-9-]{8,64}$/.test(sent) ? sent : randomUUID();
  return createHash("sha256").update(`${path}|${JSON.stringify(body)}|${action}`).digest("hex").slice(0, 64);
}

async function send(form: FormData, path: string, method: string, body: unknown, success: MessageKey, revalidate: string[], idempotent = false): Promise<PlusResult> {
  const t = await getT();
  try {
    await api(path, { method, body, ...(idempotent ? { idempotencyKey: keyFor(form, path, body) } : {}) });
  } catch (error) {
    if (error instanceof ApiError) {
      const fields = Object.values(error.fieldErrors).flat();
      return { ok: false, message: fields.length > 0 ? fields.join(" ") : error.message };
    }
    return { ok: false, message: t("ops.failed") };
  }

  for (const p of revalidate) revalidatePath(p);
  return { ok: true, message: t(success) };
}

async function refuse(key: MessageKey): Promise<PlusResult> {
  return { ok: false, message: (await getT())(key) };
}

/** The plan form, for a new plan and for changes. */
function planBody(form: FormData): Record<string, unknown> | null {
  const price = centimes(form, "price");
  const days = whole(form, "period_days");
  const minimum = text(form, "min_order") === "" ? 0 : centimes(form, "min_order");
  const perMonth = text(form, "max_per_month") === "" ? 0 : whole(form, "max_per_month");
  const multiplier = text(form, "points_multiplier_percent") === "" ? null : whole(form, "points_multiplier_percent");
  if (price === null || days === null || minimum === null || perMonth === null || (text(form, "points_multiplier_percent") !== "" && multiplier === null)) {
    return null;
  }

  return {
    name_en: text(form, "name_en"),
    name_fr: text(form, "name_fr"),
    description_en: text(form, "description_en") || null,
    description_fr: text(form, "description_fr") || null,
    ...moreLanguages(form, ["name", "description"]),
    price_minor: price,
    currency: text(form, "currency") || "CDF",
    period_days: days,
    active: on(form, "active"),
    benefits: {
      free_delivery: {
        enabled: on(form, "free_delivery"),
        min_order_minor: minimum,
        max_per_month: perMonth,
        city_ids: form.getAll("city_ids").map(String).filter(uuid),
        zone_ids: form.getAll("zone_ids").map(String).filter(uuid),
        waive: { delivery: on(form, "waive_delivery"), small_order: on(form, "waive_small_order"), busy: on(form, "waive_busy") },
      },
      points_multiplier_percent: multiplier,
      other_perks: on(form, "other_perks"),
      perks_en: text(form, "perks_en") || null,
      perks_fr: text(form, "perks_fr") || null,
    },
  };
}

export async function createPlusPlan(_s: PlusResult | null, form: FormData): Promise<PlusResult> {
  const body = planBody(form);
  if (body === null) return refuse("plus.checkNumbers");
  return send(form, "/admin/plus/plans", "POST", { code: text(form, "code").toLowerCase(), ...body }, "plus.planSaved", ["/plus"], true);
}

export async function updatePlusPlan(_s: PlusResult | null, form: FormData): Promise<PlusResult> {
  const id = text(form, "plan");
  if (!uuid(id)) return refuse("ops.failed");
  const body = planBody(form);
  if (body === null) return refuse("plus.checkNumbers");
  return send(form, `/admin/plus/plans/${id}`, "PATCH", body, "plus.planSaved", ["/plus"]);
}

export async function savePlusSettings(_s: PlusResult | null, form: FormData): Promise<PlusResult> {
  const reminder = whole(form, "reminder_days");
  const grace = whole(form, "renewal_grace_days");
  const wait = whole(form, "payment_wait_minutes");
  const trial = form.has("trial_days") ? whole(form, "trial_days") : 0;
  if (reminder === null || grace === null || wait === null || trial === null) return refuse("plus.checkNumbers");
  return send(form, "/admin/plus/settings", "PATCH", {
    payments_enabled: on(form, "payments_enabled"),
    reminder_days: reminder,
    renewal_grace_days: grace,
    payment_wait_minutes: wait,
    ...(form.has("trial_days") ? { trial_days: trial } : {}),
  }, "ops.saved", ["/plus"]);
}

/** Give Plus: a trial or a gift, to a customer by id or phone number. */
export async function grantPlus(_s: PlusResult | null, form: FormData): Promise<PlusResult> {
  const who = text(form, "customer");
  const plan = text(form, "plan_id");
  const ends = fromKinshasaInput(text(form, "ends_at"));
  if (who === "" || !uuid(plan) || ends === null) return refuse("plus.checkGrant");
  return send(form, "/admin/plus/subscribers", "POST", {
    ...(uuid(who) ? { customer_id: who } : { phone: who }),
    plan_id: plan,
    source: text(form, "source") === "gift" ? "gift" : "trial",
    ends_at: ends,
    note: text(form, "note") || null,
  }, "plus.granted", ["/plus/members"], true);
}

export async function extendPlus(_s: PlusResult | null, form: FormData): Promise<PlusResult> {
  const id = text(form, "subscription");
  const ends = fromKinshasaInput(text(form, "ends_at"));
  if (!uuid(id) || ends === null) return refuse("plus.checkGrant");
  return send(form, `/admin/plus/subscriptions/${id}/extend`, "POST", { ends_at: ends, note: text(form, "note") || null }, "ops.saved", ["/plus/members"], true);
}

export async function cancelPlus(_s: PlusResult | null, form: FormData): Promise<PlusResult> {
  const id = text(form, "subscription");
  if (!uuid(id)) return refuse("ops.failed");
  return send(form, `/admin/plus/subscriptions/${id}/cancel`, "POST", {
    immediately: on(form, "immediately"),
    reason: text(form, "reason"),
  }, "ops.saved", ["/plus/members"], true);
}

/** The whole "Points rules" form. */
export async function savePointsRules(_s: PlusResult | null, form: FormData): Promise<PlusResult> {
  const numbers = {
    points_per_1000_fc: whole(form, "points_per_1000_fc"),
    point_value: centimes(form, "point_value"),
    plus_multiplier_percent: whole(form, "plus_multiplier_percent"),
    expiry_months: whole(form, "expiry_months"),
    expiry_warning_days: whole(form, "expiry_warning_days"),
    max_points_per_order: whole(form, "max_points_per_order"),
    max_share_of_food_percent: whole(form, "max_share_of_food_percent"),
    max_earned_per_order: whole(form, "max_earned_per_order"),
    voucher_points: whole(form, "voucher_points"),
    voucher_days: whole(form, "voucher_days"),
  };
  if (Object.values(numbers).some((n) => n === null)) return refuse("plus.checkNumbers");
  const quick = text(form, "quick_points").split(/[\s,;]+/).filter(Boolean).map((p) => Number(p.replace(/\s/g, "")));
  if (quick.some((p) => !Number.isInteger(p) || p < 1)) return refuse("plus.checkNumbers");
  // "5:200, 10:500": orders this month, then the bonus points.
  const milestones = text(form, "challenge_milestones")
    .split(/[,;\n]+/)
    .map((pair) => pair.trim())
    .filter(Boolean)
    .map((pair) => {
      const [orders, points] = pair.split(":").map((n) => Number(n.replace(/\s/g, "")));
      return { orders, points };
    });
  if (milestones.some((m) => !Number.isInteger(m.orders) || m.orders < 1 || !Number.isInteger(m.points) || m.points < 1)) {
    return refuse("plus.checkNumbers");
  }

  // The on-time promise: minutes late before the points, and how many.
  const lateMinutes = form.has("on_time_late_minutes") ? whole(form, "on_time_late_minutes") : null;
  const latePoints = form.has("on_time_points") ? whole(form, "on_time_points") : null;
  if (form.has("on_time_late_minutes") && (lateMinutes === null || lateMinutes < 5 || lateMinutes > 120 || latePoints === null || latePoints < 1)) {
    return refuse("plus.checkNumbers");
  }

  return send(form, "/admin/loyalty-programme", "PATCH", {
    enabled: on(form, "enabled"),
    points_per_1000_fc: numbers.points_per_1000_fc,
    point_value_centimes: numbers.point_value,
    plus_multiplier_percent: numbers.plus_multiplier_percent,
    expiry_months: numbers.expiry_months,
    expiry_warning_days: numbers.expiry_warning_days,
    caps: {
      max_points_per_order: numbers.max_points_per_order,
      max_share_of_food_percent: numbers.max_share_of_food_percent,
      max_earned_per_order: numbers.max_earned_per_order,
    },
    redeem: {
      quick_points: quick,
      free_delivery_voucher: { enabled: on(form, "voucher_enabled"), points: numbers.voucher_points, valid_days: numbers.voucher_days },
    },
    ...(form.has("challenge_milestones") ? { challenge: { enabled: on(form, "challenge_enabled"), milestones } } : {}),
    ...(form.has("on_time_late_minutes") ? { on_time: { enabled: on(form, "on_time_enabled"), late_minutes: lateMinutes, points: latePoints } } : {}),
  }, "ops.saved", ["/points-rules"]);
}
