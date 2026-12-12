"use server";

import { randomUUID } from "node:crypto";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "../../../lib/api";
import type { FormResult } from "../../../lib/catalogue-actions";
import { getT } from "../../../lib/i18n/server";
import type { MessageKey } from "../../../lib/i18n/messages";

/**
 * The Compliance page's changes (close-out A5): send a paper, accept the
 * contract, give a payout account. Server actions, so the session token
 * stays on this server; each returns a message for its form.
 */
const text = (form: FormData, name: string): string => String(form.get(name) ?? "").trim();
const uuid = (value: string): boolean => /^[0-9a-f-]{36}$/i.test(value);
const TYPES = ["rccm", "id_nat", "nif", "owner_id", "health_permit"];
const DATE = /^\d{4}-\d{2}-\d{2}$/;
/** The API takes up to 5 MB; the server action itself up to 6. */
const MAX_BYTES = 5 * 1024 * 1024;

async function refuse(key: MessageKey): Promise<FormResult> {
  return { ok: false, message: (await getT())(key) };
}

async function send(path: string, body: unknown, success: MessageKey, key?: string): Promise<FormResult> {
  const t = await getT();

  try {
    await api(path, { method: "POST", body, ...(key ? { idempotencyKey: key } : {}) });
  } catch (error) {
    if (error instanceof ApiError) {
      const fields = Object.values(error.fieldErrors).flat();
      return { ok: false, message: fields[0] ?? error.message };
    }

    return { ok: false, message: t("common.genericFailure") };
  }

  revalidatePath("/compliance");
  revalidatePath("/setup");

  return { ok: true, message: t(success) };
}

export async function uploadDocument(_s: FormResult | null, form: FormData): Promise<FormResult> {
  const restaurant = text(form, "restaurant");
  const type = text(form, "type");
  const file = form.get("file");
  const expiresOn = text(form, "expires_on");
  const reference = text(form, "reference");

  if (!uuid(restaurant) || !TYPES.includes(type)) return refuse("common.genericFailure");
  if (!(file instanceof Blob) || file.size === 0) return refuse("compliance.chooseFile");
  if (file.size > MAX_BYTES) return refuse("compliance.fileTooBig");
  if (expiresOn !== "" && !DATE.test(expiresOn)) return refuse("compliance.badDate");

  const upload = new FormData();
  upload.set("type", type);
  upload.set("file", file);
  if (expiresOn !== "") upload.set("expires_on", expiresOn);
  if (reference !== "") upload.set("reference", reference);

  return send(`/owner/restaurants/${restaurant}/compliance/documents`, upload, "compliance.sent");
}

export async function acceptContract(_s: FormResult | null, form: FormData): Promise<FormResult> {
  const restaurant = text(form, "restaurant");
  const version = text(form, "version");
  if (!uuid(restaurant) || version === "") return refuse("common.genericFailure");
  if (form.get("read") !== "on") return refuse("compliance.confirmRead");

  return send(`/owner/restaurants/${restaurant}/compliance/contract/accept`, { version }, "compliance.accepted");
}

export async function submitPayoutAccount(_s: FormResult | null, form: FormData): Promise<FormResult> {
  const restaurant = text(form, "restaurant");
  const method = text(form, "method");
  if (!uuid(restaurant)) return refuse("common.genericFailure");

  const holder = text(form, "holder_name");
  if (holder === "") return refuse("compliance.holderNeeded");

  const body =
    method === "bank"
      ? { method, bank_name: text(form, "bank_name"), account_number: text(form, "account_number"), holder_name: holder }
      : { method: "mobile_money", network: text(form, "network"), phone: text(form, "phone"), holder_name: holder };

  // A key per submission; the button stays disabled while one is on its way.
  return send(`/owner/restaurants/${restaurant}/compliance/payout-account`, body, "compliance.payoutSent", randomUUID());
}
