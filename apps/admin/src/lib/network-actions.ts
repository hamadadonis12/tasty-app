"use server";

import { createHash, randomUUID } from "node:crypto";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";

/**
 * Network access to the admin console (docs/ops/admin-vpn.md): add or remove
 * an allowed address, and approve or deny a "Request access".
 *
 * Same contract as the console's other actions: server actions, so the
 * administrator's token stays on the server, and each returns a sentence
 * rather than throwing, so a refusal (the last VPN entry, the entry that lets
 * you in) is shown where the button is.
 */
export type NetworkResult = { ok: boolean; message: string };

const text = (form: FormData, name: string): string => String(form.get(name) ?? "").trim();

/** One key per action: a double click acts once (see partner-actions.ts). */
function keyFor(form: FormData, path: string, body: unknown): string {
  const sent = text(form, "form_id");
  const action = /^[A-Za-z0-9-]{8,64}$/.test(sent) ? sent : randomUUID();
  return createHash("sha256").update(`${path}|${JSON.stringify(body)}|${action}`).digest("hex").slice(0, 64);
}

async function failure(error: unknown): Promise<NetworkResult> {
  const t = await getT();

  if (error instanceof ApiError) {
    const fields = Object.values(error.fieldErrors).flat();
    return { ok: false, message: fields.length > 0 ? fields.join(" ") : error.message };
  }

  return { ok: false, message: t("ops.failed") };
}

/** Allow an address or range, for good or until a date. */
export async function addAllowance(_state: NetworkResult | null, form: FormData): Promise<NetworkResult> {
  const t = await getT();
  const body = {
    cidr: text(form, "cidr"),
    label: text(form, "label"),
    // A date typed in the form ends at the end of that day.
    expires_at: text(form, "expires_on") ? `${text(form, "expires_on")}T23:59:59Z` : null,
  };

  if (body.cidr === "") return { ok: false, message: t("network.needAddress") };
  if (body.label.length < 2) return { ok: false, message: t("network.needLabel") };

  try {
    await api("/admin/network/allowances", { method: "POST", body, idempotencyKey: keyFor(form, "network/allowances", body) });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/network");
  return { ok: true, message: t("network.added", { cidr: body.cidr }) };
}

/** Stop allowing an entry (the page asks to confirm first). */
export async function removeAllowance(_state: NetworkResult | null, form: FormData): Promise<NetworkResult> {
  const t = await getT();
  const id = text(form, "id");

  try {
    await api(`/admin/network/allowances/${encodeURIComponent(id)}`, {
      method: "DELETE",
      body: { reason: text(form, "reason") || null },
    });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/network");
  return { ok: true, message: t("network.removed") };
}

/** Approve a request for 24 hours, 7 days or permanently, or deny it. */
export async function decideRequest(_state: NetworkResult | null, form: FormData): Promise<NetworkResult> {
  const t = await getT();
  const id = encodeURIComponent(text(form, "id"));
  const decision = text(form, "decision");

  try {
    if (decision === "deny") {
      await api(`/admin/network/requests/${id}/deny`, { method: "POST", body: { reason: text(form, "reason") || null } });
      revalidatePath("/network");
      return { ok: true, message: t("network.denied") };
    }

    if (!["24h", "7d", "permanent"].includes(decision)) return { ok: false, message: t("network.chooseDuration") };

    const body = { duration: decision };
    await api(`/admin/network/requests/${id}/approve`, { method: "POST", body, idempotencyKey: keyFor(form, `network/requests/${id}/approve`, body) });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/network");
  return { ok: true, message: t("network.approved") };
}
