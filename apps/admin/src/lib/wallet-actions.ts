"use server";

import { createHash } from "node:crypto";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";
import { WALLET_LIMITS, WALLET_SWITCHES, toCentimes } from "./wallet-types";

/**
 * The wallet's console actions (docs/ops/wallet.md): saving the switches and
 * limits, a manual adjustment, reversing a transfer. Server actions, so the
 * token stays on the server; each returns a message rather than throwing.
 */
export type WalletResult = { ok: boolean; message: string };

const text = (form: FormData, name: string): string => String(form.get(name) ?? "").trim();
const uuid = (value: string): boolean => /^[0-9a-f-]{36}$/i.test(value);

function keyFor(path: string, body: unknown, formId: string): string {
  return createHash("sha256").update(`${path}|${JSON.stringify(body)}|${formId}`).digest("hex").slice(0, 64);
}

async function failure(error: unknown, fallback: string): Promise<WalletResult> {
  if (error instanceof ApiError) {
    const t = await getT();
    const fields = Object.values(error.fieldErrors).flat();
    const reference = typeof error.details._request_id === "string" ? error.details._request_id : null;

    return {
      ok: false,
      message: [fields.length > 0 ? fields.join(" ") : error.message, reference ? t("errors.reference", { id: reference }) : null]
        .filter((part) => part !== null && part !== "")
        .join(" "),
    };
  }

  return { ok: false, message: fallback };
}

/** Save the switches and limits. Amounts are typed in francs. */
export async function saveWalletSettings(_state: WalletResult | null, form: FormData): Promise<WalletResult> {
  const t = await getT();
  const body: Record<string, unknown> = {};

  for (const name of WALLET_SWITCHES) body[name] = form.get(name) === "on";

  for (const { key, money } of WALLET_LIMITS) {
    const raw = text(form, key);
    if (raw === "") continue;
    const value = money ? toCentimes(raw) : Number.parseInt(raw, 10);
    if (value === null || !Number.isFinite(value) || value < 0) return { ok: false, message: t("wallet.settings.badNumber", { field: t(`wallet.limit.${key}`) }) };
    const [group, leaf] = key.split(".");
    if (leaf) body[group] = { ...((body[group] as Record<string, number>) ?? {}), [leaf]: value };
    else body[group] = value;
  }

  try {
    await api("/admin/wallet/settings", { method: "PUT", body });
  } catch (error) {
    return failure(error, t("wallet.settings.failed"));
  }

  revalidatePath("/wallet/settings");
  revalidatePath("/wallet");

  return { ok: true, message: t("wallet.settings.saved") };
}

/** Add (positive) or take (negative) money by hand, with a reason the customer sees. */
export async function adjustWallet(_state: WalletResult | null, form: FormData): Promise<WalletResult> {
  const t = await getT();
  const customer = text(form, "customer");
  const reason = text(form, "reason");
  const amount = toCentimes(text(form, "amount"));
  const direction = text(form, "direction") === "debit" ? -1 : 1;
  const formId = text(form, "form_id") || String(Date.now());

  if (!uuid(customer)) return { ok: false, message: t("wallet.adjust.failed") };
  if (amount === null || amount <= 0) return { ok: false, message: t("wallet.adjust.amount") };
  if (reason.length < 5) return { ok: false, message: t("wallet.adjust.reason") };

  const path = `/admin/wallet/customers/${customer}/adjustments`;
  const body = { amount_centimes: direction * amount, reason };

  try {
    await api(path, { method: "POST", body, idempotencyKey: keyFor(path, body, formId) });
  } catch (error) {
    return failure(error, t("wallet.adjust.failed"));
  }

  revalidatePath(`/wallet/customers/${customer}`);

  return { ok: true, message: t("wallet.adjust.done") };
}

/** Take a completed transfer back, with a reason. Finance only. */
export async function reverseTransfer(_state: WalletResult | null, form: FormData): Promise<WalletResult> {
  const t = await getT();
  const transfer = text(form, "transfer");
  const reason = text(form, "reason");

  if (!uuid(transfer)) return { ok: false, message: t("wallet.reverse.failed") };
  if (reason.length < 5) return { ok: false, message: t("wallet.reverse.reason") };

  const path = `/admin/wallet/transfers/${transfer}/reverse`;

  try {
    await api(path, { method: "POST", body: { reason }, idempotencyKey: keyFor(path, { reason }, transfer) });
  } catch (error) {
    return failure(error, t("wallet.reverse.failed"));
  }

  revalidatePath("/wallet");

  return { ok: true, message: t("wallet.reverse.done") };
}
