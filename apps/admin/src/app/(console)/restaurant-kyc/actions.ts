"use server";

import { createHash } from "node:crypto";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "../../../lib/api";
import { getT } from "../../../lib/i18n/server";
import type { MessageKey } from "../../../lib/i18n/messages";
import { basisPoints } from "./types";

/**
 * Restaurant KYC changes from the console (close-out A5): deciding a paper,
 * writing and publishing a contract version, verifying or refusing a payout
 * account. Server actions that return a message, never a silent failure,
 * each with a duplicate-protection key.
 */
export type KycResult = { ok: boolean; message: string };

const text = (form: FormData, name: string): string => String(form.get(name) ?? "").trim();
const uuid = (value: string): boolean => /^[0-9a-f-]{36}$/i.test(value);
const DATE = /^\d{4}-\d{2}-\d{2}$/;

function keyFor(path: string, body: unknown): string {
  const window = Math.floor(Date.now() / 120_000);
  return createHash("sha256").update(`${path}|${JSON.stringify(body)}|${window}`).digest("hex").slice(0, 64);
}

async function send(path: string, body: unknown, success: MessageKey, revalidate: string[]): Promise<KycResult> {
  const t = await getT();

  try {
    await api(path, { method: "POST", body, idempotencyKey: keyFor(path, body) });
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

async function refuse(key: MessageKey): Promise<KycResult> {
  return { ok: false, message: (await getT())(key) };
}

export async function approveDocument(_s: KycResult | null, form: FormData): Promise<KycResult> {
  const id = text(form, "document");
  const expiresOn = text(form, "expires_on");
  if (!uuid(id)) return refuse("ops.failed");
  if (expiresOn !== "" && !DATE.test(expiresOn)) return refuse("rkyc.badDate");

  return send(
    `/admin/restaurant-kyc/documents/${id}/review`,
    { decision: "approved", ...(expiresOn !== "" ? { expires_on: expiresOn } : {}) },
    "rkyc.approved",
    ["/restaurant-kyc"],
  );
}

export async function rejectDocument(_s: KycResult | null, form: FormData): Promise<KycResult> {
  const id = text(form, "document");
  const reason = text(form, "reason");
  if (!uuid(id)) return refuse("ops.failed");
  if (reason === "") return refuse("rkyc.reasonNeeded");

  return send(`/admin/restaurant-kyc/documents/${id}/review`, { decision: "rejected", reason }, "rkyc.rejected", ["/restaurant-kyc"]);
}

/** A new contract version, a draft until published. */
export async function draftContract(_s: KycResult | null, form: FormData): Promise<KycResult> {
  const commission = basisPoints(text(form, "commission"));
  const restaurant = text(form, "restaurant_id");
  const body = {
    version: text(form, "version"),
    title: text(form, "title"),
    body: text(form, "body"),
    payout_terms: text(form, "payout_terms"),
    language: text(form, "language") || "fr",
    commission_bps: commission,
    ...(restaurant !== "" ? { restaurant_id: restaurant } : {}),
  };
  if (body.version === "" || body.title === "" || body.body === "" || body.payout_terms === "") return refuse("rkyc.contractMissing");
  if (commission === null) return refuse("rkyc.badCommission");
  if (restaurant !== "" && !uuid(restaurant)) return refuse("rkyc.badRestaurant");

  return send("/admin/restaurant-kyc/contracts", body, "rkyc.drafted", ["/restaurant-kyc/contracts"]);
}

export async function publishContract(_s: KycResult | null, form: FormData): Promise<KycResult> {
  const id = text(form, "contract");
  if (!uuid(id)) return refuse("ops.failed");

  return send(`/admin/restaurant-kyc/contracts/${id}/publish`, {}, "rkyc.published", ["/restaurant-kyc/contracts"]);
}

export async function verifyRestaurantPayout(_s: KycResult | null, form: FormData): Promise<KycResult> {
  const id = text(form, "account");
  if (!uuid(id)) return refuse("ops.failed");

  return send(`/admin/restaurant-kyc/payout-accounts/${id}/verify`, {}, "payout.verified", [
    "/restaurant-kyc/payout-accounts",
    `/restaurant-kyc/payout-accounts/${id}`,
  ]);
}

export async function rejectRestaurantPayout(_s: KycResult | null, form: FormData): Promise<KycResult> {
  const id = text(form, "account");
  const reason = text(form, "reason");
  if (!uuid(id)) return refuse("ops.failed");
  if (reason === "") return refuse("payout.reasonNeeded");

  return send(`/admin/restaurant-kyc/payout-accounts/${id}/reject`, { reason }, "payout.rejected", [
    "/restaurant-kyc/payout-accounts",
    `/restaurant-kyc/payout-accounts/${id}`,
  ]);
}
