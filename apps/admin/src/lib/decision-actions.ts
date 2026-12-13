"use server";

import { createHash } from "node:crypto";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";

/**
 * The console's actions for the operating features: delivery fees and tax
 * (audit G-115), risk flags (G-118), restaurant applications (G-120),
 * expiring driver documents (G-121) and failed deliveries (G-131).
 *
 * Like the rest of the console, each is a server action that returns a
 * sentence rather than throwing, so a refusal is always shown.
 */
export type OpsResult = { ok: boolean; message: string };

function keyFor(path: string, body: unknown = null): string {
  const window = Math.floor(Date.now() / 120_000);
  return createHash("sha256").update(`${path}|${JSON.stringify(body)}|${window}`).digest("hex").slice(0, 64);
}

async function failure(error: unknown): Promise<OpsResult> {
  const t = await getT();

  if (error instanceof ApiError) {
    const fields = Object.values(error.fieldErrors).flat();
    const hint = typeof error.details.hint === "string" ? error.details.hint : null;
    const parts = [fields.length > 0 ? fields.join(" ") : error.message, hint];

    return { ok: false, message: parts.filter((part) => part !== null && part !== "").join(" ") };
  }

  return { ok: false, message: t("ops.failed") };
}

const text = (form: FormData, name: string): string => String(form.get(name) ?? "").trim();

/** Francs typed by a person, as centimes; empty is "not set". */
function centimes(form: FormData, name: string): number | null {
  const raw = text(form, name).replace(/[\s ,]/g, "");
  if (raw === "") return null;
  const value = Number(raw);
  return Number.isFinite(value) && value >= 0 ? Math.round(value * 100) : null;
}

/**
 * The first amount box holding something that is not an amount of 0 or
 * more (staging report, S22): "-500" used to become "not set" and then 0,
 * saved without a word. Null when every box is empty or a usable amount.
 */
function badAmount(form: FormData, names: string[]): string | null {
  for (const name of names) {
    const raw = text(form, name);
    if (raw !== "" && centimes(form, name) === null) return raw;
  }
  return null;
}

function whole(form: FormData, name: string): number | null {
  const raw = text(form, name);
  if (raw === "") return null;
  const value = Number(raw);
  return Number.isInteger(value) && value >= 0 ? value : null;
}

/**
 * Distance bands typed one per line as "rings: francs", e.g. "3: 1500".
 * Returned as the API wants them, or null when the box is empty.
 */
export async function parseBands(raw: string): Promise<{ up_to_rings: number; fee_centimes: number }[] | null> {
  const lines = raw
    .split(/\n|;/)
    .map((line) => line.trim())
    .filter((line) => line !== "");

  if (lines.length === 0) return null;

  return lines.map((line) => {
    const [rings, francs] = line.split(":").map((part) => Number(part.trim().replace(/[\s ,]/g, "")));
    if (!Number.isInteger(rings) || rings! < 0 || !Number.isFinite(francs) || francs! < 0) {
      throw new Error(line);
    }
    return { up_to_rings: rings!, fee_centimes: Math.round(francs! * 100) };
  });
}

/** Create or change a delivery fee rule (G-115). */
export async function saveFeeRule(_state: OpsResult | null, form: FormData): Promise<OpsResult> {
  const t = await getT();
  const id = text(form, "id");

  let bands: { up_to_rings: number; fee_centimes: number }[] | null;
  try {
    bands = await parseBands(text(form, "distance_bands"));
  } catch (error) {
    return { ok: false, message: t("pricing.badBand", { line: error instanceof Error ? error.message : "" }) };
  }

  const bad = badAmount(form, ["base_fee", "per_ring", "max_fee", "minimum_order", "small_order_threshold", "small_order_fee"]);
  if (bad !== null) return { ok: false, message: t("pricing.badAmount", { value: bad }) };

  const body: Record<string, unknown> = {
    name: text(form, "name"),
    base_fee_centimes: centimes(form, "base_fee") ?? 0,
    per_ring_centimes: centimes(form, "per_ring") ?? 0,
    max_fee_centimes: centimes(form, "max_fee"),
    distance_bands: bands,
    minimum_order_centimes: centimes(form, "minimum_order"),
    small_order_threshold_centimes: centimes(form, "small_order_threshold"),
    small_order_fee_centimes: centimes(form, "small_order_fee"),
    // The money the amounts are in; other currencies are converted (G-40).
    currency: text(form, "currency") === "USD" ? "USD" : "CDF",
    active: form.get("active") === "on",
  };

  if (id === "") {
    const zone = text(form, "zone_id");
    if (zone !== "") body.zone_id = zone;
  }

  if (body.name === "") return { ok: false, message: t("pricing.needName") };

  try {
    await api(id === "" ? "/admin/pricing/fee-rules" : `/admin/pricing/fee-rules/${id}`, {
      method: id === "" ? "POST" : "PATCH",
      body,
      ...(id === "" ? { idempotencyKey: keyFor("fee-rules", body) } : {}),
    });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/pricing");
  return { ok: true, message: t("pricing.saved") };
}

/** Delete a switched-off delivery fee rule (staging report, S22). Audited by the API. */
export async function deleteFeeRule(_state: OpsResult | null, form: FormData): Promise<OpsResult> {
  const t = await getT();
  const id = text(form, "id");
  if (!/^[0-9a-f-]{36}$/i.test(id)) return { ok: false, message: t("ops.failed") };

  try {
    await api(`/admin/pricing/fee-rules/${id}`, { method: "DELETE" });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/pricing");
  return { ok: true, message: t("pricing.deleted") };
}

/** Create or change a tax rate (G-115). The rate is typed as a percentage. */
export async function saveTaxRate(_state: OpsResult | null, form: FormData): Promise<OpsResult> {
  const t = await getT();
  const id = text(form, "id");
  const percent = Number(text(form, "rate_percent").replace(",", "."));

  if (!Number.isFinite(percent) || percent < 0 || percent > 100) {
    return { ok: false, message: t("pricing.badRate") };
  }

  const body: Record<string, unknown> = {
    label: text(form, "label") || "VAT",
    rate_basis_points: Math.round(percent * 100),
    inclusive: form.get("inclusive") === "on",
    applies_to_fees: form.get("applies_to_fees") === "on",
    active: form.get("active") === "on",
  };

  if (id === "") {
    body.country_code = text(form, "country_code").toUpperCase();
    body.city = text(form, "city") || null;
  }

  try {
    await api(id === "" ? "/admin/pricing/tax-rates" : `/admin/pricing/tax-rates/${id}`, {
      method: id === "" ? "POST" : "PATCH",
      body,
      ...(id === "" ? { idempotencyKey: keyFor("tax-rates", body) } : {}),
    });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/pricing");
  return { ok: true, message: t("pricing.saved") };
}

/** Clear or confirm a risk flag (G-118). */
export async function resolveRiskFlag(_state: OpsResult | null, form: FormData): Promise<OpsResult> {
  const t = await getT();
  const flag = text(form, "flag");
  const decision = text(form, "decision");

  try {
    await api(`/admin/risk/flags/${flag}/resolve`, {
      method: "POST",
      body: { decision, note: text(form, "note") || null },
    });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/risk");
  return { ok: true, message: t("risk.decided") };
}

/** Let a held order go to drivers (G-118). */
export async function releaseHold(_state: OpsResult | null, form: FormData): Promise<OpsResult> {
  const t = await getT();
  const order = text(form, "order");
  const body = { note: text(form, "note") || null };

  try {
    await api(`/admin/orders/${order}/release-hold`, {
      method: "POST",
      body,
      idempotencyKey: keyFor(`release/${order}`, body),
    });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/risk");
  revalidatePath(`/orders/${order}`);
  return { ok: true, message: t("risk.released") };
}

/** The risk thresholds (G-118). */
export async function saveRiskSettings(_state: OpsResult | null, form: FormData): Promise<OpsResult> {
  const t = await getT();
  const number = (name: string) => whole(form, name) ?? undefined;
  const francs = (name: string) => centimes(form, name) ?? undefined;
  const on = (name: string) => form.get(name) === "on";

  const body = {
    hold_before_dispatch: on("hold_before_dispatch"),
    failed_handover: { enabled: on("failed_handover.enabled"), count: number("failed_handover.count"), window_hours: number("failed_handover.window_hours") },
    cancellations: { enabled: on("cancellations.enabled"), count: number("cancellations.count"), window_days: number("cancellations.window_days") },
    new_account_cash: {
      enabled: on("new_account_cash.enabled"),
      account_age_days: number("new_account_cash.account_age_days"),
      order_total_centimes: francs("new_account_cash.order_total"),
    },
    shared_device: { enabled: on("shared_device.enabled"), accounts: number("shared_device.accounts") },
  };

  try {
    await api("/admin/risk/settings", { method: "PUT", body });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/risk");
  return { ok: true, message: t("risk.settingsSaved") };
}

/** Close a failed delivery: the food came back or was thrown away (G-131). */
export async function resolveFailure(_state: OpsResult | null, form: FormData): Promise<OpsResult> {
  const t = await getT();
  const failureId = text(form, "failure");
  const body = { outcome: text(form, "outcome"), note: text(form, "note") || null };

  try {
    await api(`/admin/delivery-failures/${failureId}/resolve`, {
      method: "POST",
      body,
      idempotencyKey: keyFor(`failure/${failureId}`, body),
    });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/delivery-failures");
  return { ok: true, message: t("failures.resolved") };
}

/** Approve or reject a restaurant's application (G-120). */
export async function decideApplication(_state: OpsResult | null, form: FormData): Promise<OpsResult> {
  const t = await getT();
  const application = text(form, "application");
  const decision = text(form, "decision");
  const note = text(form, "note");

  if (decision === "reject" && note.length < 3) {
    return { ok: false, message: t("applications.needReason") };
  }

  let invited = true;

  try {
    const body = decision === "approve" ? { note: note || null } : { reason: note };
    const result = await api<{ invitation_sent?: boolean }>(`/admin/restaurant-applications/${application}/${decision}`, {
      method: "POST",
      body,
      idempotencyKey: keyFor(`application/${application}/${decision}`, body),
    });
    invited = result?.invitation_sent !== false;
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/applications");
  revalidatePath("/restaurants");

  if (decision === "reject") return { ok: true, message: t("applications.rejected") };
  return { ok: true, message: invited ? t("applications.approved") : t("applications.approvedNotEmailed") };
}

/** Approve or reject one driver document, with its expiry date (G-121). */
export async function reviewDocument(_state: OpsResult | null, form: FormData): Promise<OpsResult> {
  const t = await getT();
  const driver = text(form, "driver");
  const document = text(form, "document");
  const body = {
    decision: text(form, "decision"),
    expires_on: text(form, "expires_on") || null,
    note: text(form, "note") || null,
  };

  try {
    await api(`/admin/drivers/${driver}/documents/${document}/review`, {
      method: "POST",
      body,
      idempotencyKey: keyFor(`document/${document}`, body),
    });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath(`/drivers/${driver}`);
  revalidatePath("/drivers/documents");
  return { ok: true, message: t("documents.reviewed") };
}

/**
 * A busy-time rule as the form holds it (tracker G-124). Amounts are typed in
 * francs (or dollars), percentages as percentages, the demand level as
 * "waiting orders per driver".
 */
export async function busyRuleBody(form: FormData): Promise<Record<string, unknown>> {
  const type = text(form, "surcharge_type") === "percent" ? "percent" : "fixed";
  const days = form.getAll("days").map((d) => Number(d)).filter((d) => Number.isInteger(d) && d >= 0 && d <= 6);
  const ratio = Number(text(form, "demand_ratio").replace(",", "."));
  const percent = (name: string) => {
    const value = Number(text(form, name).replace(",", "."));
    return Number.isFinite(value) && value >= 0 ? Math.round(value * 100) : 0;
  };

  const body: Record<string, unknown> = {
    name: text(form, "name"),
    city_id: text(form, "city_id") === "" ? null : text(form, "city_id"),
    days: days.length === 0 ? null : days,
    starts_at: days.length === 0 ? null : text(form, "starts_at") || null,
    ends_at: days.length === 0 ? null : text(form, "ends_at") || null,
    demand_ratio_basis_points: text(form, "demand_ratio") !== "" && Number.isFinite(ratio) && ratio > 0 ? Math.round(ratio * 10000) : null,
    demand_min_waiting: whole(form, "demand_min_waiting") ?? 3,
    surcharge_type: type,
    surcharge_value: type === "percent" ? percent("surcharge_percent") : (centimes(form, "surcharge_amount") ?? 0),
    max_surcharge_centimes: centimes(form, "max_surcharge"),
    currency: text(form, "currency") === "USD" ? "USD" : "CDF",
    driver_share_basis_points: Math.min(10000, percent("driver_share_percent")),
    active: form.get("active") === "on",
  };

  return body;
}

/** Create or change a busy-time delivery fee rule (tracker G-124). */
export async function saveBusyRule(_state: OpsResult | null, form: FormData): Promise<OpsResult> {
  const t = await getT();
  const id = text(form, "id");
  const bad = badAmount(form, ["surcharge_amount", "max_surcharge"]);
  if (bad !== null) return { ok: false, message: t("pricing.badAmount", { value: bad }) };
  const body = await busyRuleBody(form);

  if (body.name === "") return { ok: false, message: t("pricing.needName") };

  try {
    await api(id === "" ? "/admin/pricing/busy-fee-rules" : `/admin/pricing/busy-fee-rules/${id}`, {
      method: id === "" ? "POST" : "PATCH",
      body,
      ...(id === "" ? { idempotencyKey: keyFor("busy-fee-rules", body) } : {}),
    });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/pricing");
  return { ok: true, message: t("pricing.saved") };
}

/** What a busy-time rule would charge, without saving it (tracker G-124). */
export async function previewBusyRule(_state: OpsResult | null, form: FormData): Promise<OpsResult> {
  const t = await getT();
  const body = await busyRuleBody(form);
  body.name = body.name === "" ? "Preview" : body.name;
  body.delivery_fee_centimes = centimes(form, "preview_fee") ?? 0;
  const at = text(form, "preview_at");
  if (at !== "") body.at = at;
  const waiting = whole(form, "preview_waiting");
  const online = whole(form, "preview_online");
  if (waiting !== null && online !== null) {
    body.waiting_orders = waiting;
    body.online_drivers = online;
  }

  try {
    const result = await api<{
      applies: boolean;
      reason: string | null;
      currency: string;
      busy_fee_centimes: number;
      driver_share_centimes: number;
      customer_pays_centimes: number;
    }>("/admin/pricing/busy-fee-rules/preview", { method: "POST", body });

    if (!result.applies) return { ok: true, message: t("pricing.busy.previewNone") };

    const fc = (c: number) => `${(c / 100).toLocaleString("fr-FR")} ${result.currency === "USD" ? "USD" : "FC"}`;
    return {
      ok: true,
      message: t("pricing.busy.previewApplies", {
        reason: result.reason === "demand" ? t("pricing.busy.reasonDemand") : t("pricing.busy.reasonSchedule"),
        fee: fc(result.busy_fee_centimes),
        share: fc(result.driver_share_centimes),
        total: fc(result.customer_pays_centimes),
      }),
    };
  } catch (error) {
    return await failure(error);
  }
}
