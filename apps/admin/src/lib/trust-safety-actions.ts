"use server";

import { createHash } from "node:crypto";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";
import { trustRulesBody } from "./trust-safety-types";

/**
 * The risk page's trust and safety actions (enterprise gaps B4): save the
 * rules, block the phone or number behind a flag, lift a block. Each returns
 * a sentence rather than throwing, so a refusal is always shown.
 */
export type TrustResult = { ok: boolean; message: string };

const text = (form: FormData, name: string): string => String(form.get(name) ?? "").trim();

async function failure(error: unknown): Promise<TrustResult> {
  const t = await getT();

  if (error instanceof ApiError) {
    const fields = Object.values(error.fieldErrors).flat();
    return { ok: false, message: fields.length > 0 ? fields.join(" ") : error.message };
  }

  return { ok: false, message: t("ops.failed") };
}

/** The rules editor: velocity, promotion limits, app integrity, driver positions. */
export async function saveTrustRules(_state: TrustResult | null, form: FormData): Promise<TrustResult> {
  const t = await getT();

  try {
    await api("/admin/risk/rules", { method: "PUT", body: trustRulesBody(form) });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/risk");
  return { ok: true, message: t("risk.settingsSaved") };
}

/** Block the phone ("device") or the customer's number ("phone") behind a flag. */
export async function blockFromFlag(_state: TrustResult | null, form: FormData): Promise<TrustResult> {
  const t = await getT();
  const flag = text(form, "flag");
  const days = text(form, "days");
  const body = { type: text(form, "type"), reason: text(form, "reason"), days: days === "" ? null : Number(days) };
  const window = Math.floor(Date.now() / 120_000);

  try {
    await api(`/admin/risk/flags/${flag}/block`, {
      method: "POST",
      body,
      idempotencyKey: createHash("sha256").update(`block/${flag}|${JSON.stringify(body)}|${window}`).digest("hex").slice(0, 64),
    });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/risk");
  return { ok: true, message: t("risk.blocked") };
}

export async function liftBlock(_state: TrustResult | null, form: FormData): Promise<TrustResult> {
  const t = await getT();

  try {
    await api(`/admin/risk/blocks/${text(form, "block")}/lift`, { method: "POST", body: { note: text(form, "note") || null } });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/risk");
  return { ok: true, message: t("risk.lifted") };
}
