"use server";

import { createHash, randomUUID } from "node:crypto";

import { revalidatePath } from "next/cache";
import { redirect } from "next/navigation";

import { ApiError, api } from "./api";
import type { OpsResult } from "./decision-actions";
import { getT } from "./i18n/server";

/**
 * Fleet partners (docs/fleet/README.md): courier companies, their portal
 * logins, which drivers work for them, and the cash they hand in. Server
 * actions like the console's others: the token stays on the server, and
 * each answers with a sentence rather than throwing.
 */
const text = (form: FormData, name: string): string => String(form.get(name) ?? "").trim();

/** One duplicate-protection key per administrator action (review of PR #60). */
function keyFor(form: FormData, path: string, body: unknown): string {
  const sent = text(form, "form_id");
  const action = /^[A-Za-z0-9-]{8,64}$/.test(sent) ? sent : randomUUID();
  return createHash("sha256").update(`${path}|${JSON.stringify(body)}|${action}`).digest("hex").slice(0, 64);
}

async function failure(error: unknown): Promise<OpsResult> {
  if (error instanceof ApiError) {
    const fields = Object.values(error.fieldErrors).flat();
    return { ok: false, message: fields.length > 0 ? fields.join(" ") : error.message };
  }
  return { ok: false, message: (await getT())("ops.failed") };
}

export async function createFleet(_state: OpsResult | null, form: FormData): Promise<OpsResult> {
  const body = {
    name: text(form, "name"),
    city_id: text(form, "city_id"),
    contact_name: text(form, "contact_name") || null,
    contact_phone: text(form, "contact_phone") || null,
    contact_email: text(form, "contact_email") || null,
    require_shift: form.get("require_shift") === "on",
    owner_name: text(form, "owner_name"),
    owner_email: text(form, "owner_email"),
  };
  let id: string;

  try {
    const created = await api<{ id: string }>("/admin/fleets", { method: "POST", body, idempotencyKey: keyFor(form, "/admin/fleets", body) });
    id = created.id;
  } catch (error) {
    return failure(error);
  }

  revalidatePath("/fleets");
  redirect(`/fleets/${id}`);
}

export async function updateFleet(_state: OpsResult | null, form: FormData): Promise<OpsResult> {
  const t = await getT();
  const id = text(form, "id");
  try {
    await api(`/admin/fleets/${id}`, {
      method: "PATCH",
      body: {
        name: text(form, "name"),
        contact_name: text(form, "contact_name") || null,
        contact_phone: text(form, "contact_phone") || null,
        contact_email: text(form, "contact_email") || null,
        require_shift: form.get("require_shift") === "on",
      },
    });
  } catch (error) {
    return failure(error);
  }
  revalidatePath(`/fleets/${id}`);
  return { ok: true, message: t("fleets.saved") };
}

export async function setFleetStatus(_state: OpsResult | null, form: FormData): Promise<OpsResult> {
  const t = await getT();
  const id = text(form, "id");
  const to = text(form, "to") === "suspend" ? "suspend" : "reactivate";
  try {
    await api(`/admin/fleets/${id}/${to}`, { method: "POST", body: { reason: text(form, "reason") } });
  } catch (error) {
    return failure(error);
  }
  revalidatePath(`/fleets/${id}`);
  return { ok: true, message: to === "suspend" ? t("fleets.suspendedDone") : t("fleets.reactivatedDone") };
}

export async function addFleetMember(_state: OpsResult | null, form: FormData): Promise<OpsResult> {
  const t = await getT();
  const id = text(form, "id");
  try {
    const result = await api<{ invitation_sent: boolean }>(`/admin/fleets/${id}/members`, {
      method: "POST",
      body: { name: text(form, "name"), email: text(form, "email"), role: text(form, "role") || "dispatcher" },
    });
    revalidatePath(`/fleets/${id}`);
    return { ok: true, message: result.invitation_sent ? t("fleets.invited") : t("fleets.invitedNoMail") };
  } catch (error) {
    return failure(error);
  }
}

export async function removeFleetMember(_state: OpsResult | null, form: FormData): Promise<OpsResult> {
  const t = await getT();
  const id = text(form, "id");
  try {
    await api(`/admin/fleets/${id}/members/${encodeURIComponent(text(form, "member"))}`, { method: "DELETE" });
  } catch (error) {
    return failure(error);
  }
  revalidatePath(`/fleets/${id}`);
  return { ok: true, message: t("fleets.removed") };
}

/** Move a driver to this fleet, or (fleet "tastylife") back to TastyLife's own drivers. */
export async function assignFleetDriver(_state: OpsResult | null, form: FormData): Promise<OpsResult> {
  const t = await getT();
  const id = text(form, "id");
  const target = text(form, "target") === "tastylife" ? "tastylife" : id;
  try {
    await api(`/admin/fleets/${target}/drivers`, { method: "POST", body: { driver_id: text(form, "driver_id"), reason: text(form, "reason") } });
  } catch (error) {
    return failure(error);
  }
  revalidatePath(`/fleets/${id}`);
  return { ok: true, message: target === "tastylife" ? t("fleets.movedBack") : t("fleets.moved") };
}

export async function recordFleetHandIn(_state: OpsResult | null, form: FormData): Promise<OpsResult> {
  const t = await getT();
  const id = text(form, "id");
  const amount = Math.round(Number(text(form, "amount").replace(/\s/g, "").replace(",", ".")) * 100);
  if (!Number.isFinite(amount) || amount <= 0) return { ok: false, message: t("fleets.enterAmount") };
  const body = { amount_minor: amount, currency: text(form, "currency") || "CDF", note: text(form, "note") || null };
  try {
    await api(`/admin/fleets/${id}/cash-hand-ins`, { method: "POST", body, idempotencyKey: keyFor(form, `/admin/fleets/${id}/cash-hand-ins`, body) });
  } catch (error) {
    return failure(error);
  }
  revalidatePath(`/fleets/${id}`);
  return { ok: true, message: t("fleets.handInDone") };
}
