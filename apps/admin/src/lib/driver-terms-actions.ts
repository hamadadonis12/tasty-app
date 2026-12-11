"use server";

import { createHash } from "node:crypto";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";
import type { MessageKey } from "./i18n/messages";

/**
 * The driver agreement and payout accounts (tracker G-121): writing and
 * publishing a version of the terms, and verifying or refusing where a
 * driver is paid. Same contract as actions.ts: server actions that return a
 * message, never a silent failure, with a duplicate-protection key.
 */
export type TermsResult = { ok: boolean; message: string };

const text = (form: FormData, name: string): string => String(form.get(name) ?? "").trim();
const uuid = (value: string): boolean => /^[0-9a-f-]{36}$/i.test(value);

function keyFor(path: string, body: unknown): string {
  const window = Math.floor(Date.now() / 120_000);
  return createHash("sha256").update(`${path}|${JSON.stringify(body)}|${window}`).digest("hex").slice(0, 64);
}

async function send(path: string, body: unknown, success: MessageKey, revalidate: string[]): Promise<TermsResult> {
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

async function refuse(key: MessageKey): Promise<TermsResult> {
  return { ok: false, message: (await getT())(key) };
}

/** A new version of the terms, kept as a draft until published. */
export async function draftAgreement(_s: TermsResult | null, form: FormData): Promise<TermsResult> {
  const body = {
    version: text(form, "version"),
    title: text(form, "title"),
    body: text(form, "body"),
    language: text(form, "language") || "fr",
  };
  if (body.version === "" || body.title === "" || body.body === "") return refuse("terms.missing");

  return send("/admin/drivers/agreements", body, "terms.drafted", ["/drivers/agreements"]);
}

/** Put a draft in force: every driver must accept it before going online again. */
export async function publishAgreement(_s: TermsResult | null, form: FormData): Promise<TermsResult> {
  const id = text(form, "agreement");
  if (!uuid(id)) return refuse("ops.failed");

  return send(`/admin/drivers/agreements/${id}/publish`, {}, "terms.published", ["/drivers/agreements"]);
}

export async function verifyPayoutAccount(_s: TermsResult | null, form: FormData): Promise<TermsResult> {
  const id = text(form, "account");
  if (!uuid(id)) return refuse("ops.failed");

  return send(`/admin/drivers/payout-accounts/${id}/verify`, {}, "payout.verified", ["/drivers/payout-accounts", `/drivers/payout-accounts/${id}`]);
}

export async function rejectPayoutAccount(_s: TermsResult | null, form: FormData): Promise<TermsResult> {
  const id = text(form, "account");
  if (!uuid(id)) return refuse("ops.failed");
  const reason = text(form, "reason");
  if (reason === "") return refuse("payout.reasonNeeded");

  return send(`/admin/drivers/payout-accounts/${id}/reject`, { reason }, "payout.rejected", ["/drivers/payout-accounts", `/drivers/payout-accounts/${id}`]);
}
