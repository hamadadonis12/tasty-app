"use server";

import { createHash } from "node:crypto";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";
import { isGoodwillReason, type BroadcastPreview } from "./support-types";
import { moreLanguages } from "@/lib/more-languages";

/**
 * Goodwill points and messages to many people (tracker G-129, G-127/#51).
 *
 * Same contract as actions.ts: server actions, so the token stays on the
 * server; each returns a message rather than throwing.
 */
export type SupportResult = { ok: boolean; message: string };

export type PreviewResult = { ok: boolean; message: string; preview?: BroadcastPreview };

const text = (form: FormData, name: string): string => String(form.get(name) ?? "").trim();
const uuid = (value: string): boolean => /^[0-9a-f-]{36}$/i.test(value);

/**
 * A duplicate-protection key for one request. The form carries an id made
 * when it was drawn, so a double click or a resent form sends the same key
 * and the API gives once - while a second, deliberate gift made from a fresh
 * form is a new request.
 */
function keyFor(path: string, body: unknown, formId: string): string {
  return createHash("sha256").update(`${path}|${JSON.stringify(body)}|${formId}`).digest("hex").slice(0, 64);
}

async function failure(error: unknown, fallback: string): Promise<SupportResult> {
  if (error instanceof ApiError) {
    const t = await getT();
    const fields = Object.values(error.fieldErrors).flat();
    const hint = typeof error.details.hint === "string" ? error.details.hint : null;
    const reference = typeof error.details._request_id === "string" ? error.details._request_id : null;

    return {
      ok: false,
      message: [fields.length > 0 ? fields.join(" ") : error.message, hint, reference ? t("errors.reference", { id: reference }) : null]
        .filter((part) => part !== null && part !== "")
        .join(" "),
    };
  }

  return { ok: false, message: fallback };
}

/**
 * Give a customer goodwill points, with the reason chosen from the list (the
 * customer sees it, plan S5) and the words support recorded (staff only).
 */
export async function giveGoodwill(_state: SupportResult | null, form: FormData): Promise<SupportResult> {
  const t = await getT();
  const customer = text(form, "customer");
  const reason = text(form, "reason");
  const reasonCode = text(form, "reason_code");
  const points = Number.parseInt(text(form, "points"), 10);
  const formId = text(form, "form_id") || String(Date.now());

  if (!uuid(customer)) return { ok: false, message: t("customers.goodwillFailed") };
  if (!Number.isFinite(points) || points < 1) return { ok: false, message: t("customers.goodwillPoints") };
  if (!isGoodwillReason(reasonCode)) return { ok: false, message: t("customers.goodwillReasonCodeMissing") };
  if (reason.length < 5) return { ok: false, message: t("customers.goodwillReason") };

  const path = `/admin/customers/${customer}/goodwill`;
  const body = { points, reason, reason_code: reasonCode };
  let balance: number;

  try {
    const result = await api<{ balance: number }>(path, { method: "POST", body, idempotencyKey: keyFor(path, body, formId) });
    balance = result.balance;
  } catch (error) {
    return failure(error, t("customers.goodwillFailed"));
  }

  revalidatePath(`/customers/${customer}`);

  return { ok: true, message: t("customers.goodwillDone", { points, balance }) };
}

function broadcastBody(form: FormData) {
  const audience = text(form, "audience");
  const kind = audience === "drivers" ? "service" : text(form, "kind") === "service" ? "service" : "offers";
  const city = text(form, "city_id");

  return {
    audience: audience === "drivers" ? "drivers" : "customers",
    kind,
    ...(uuid(city) ? { city_id: city } : {}),
  } as { audience: "customers" | "drivers"; kind: "offers" | "service"; city_id?: string };
}

/** How many people the message would reach now. */
export async function previewBroadcast(_state: PreviewResult | null, form: FormData): Promise<PreviewResult> {
  const t = await getT();
  const query = new URLSearchParams(broadcastBody(form));

  try {
    const preview = await api<BroadcastPreview>(`/admin/broadcasts/preview?${query}`);
    // "0 phones" explained in plain words (staging report, S8).
    const why = preview.push_configured === false ? ` ${t("messages.pushNotSetUp")}` : preview.with_app === 0 && preview.people > 0 ? ` ${t("messages.noPhones")}` : "";
    return { ok: true, message: t("messages.previewCount", { count: preview.people, app: preview.with_app }) + why, preview };
  } catch (error) {
    return failure(error, t("messages.failed"));
  }
}

/** Send a message to many people. The API queues it and sends it in batches. */
export async function sendBroadcast(_state: SupportResult | null, form: FormData): Promise<SupportResult> {
  const t = await getT();
  const body = {
    ...broadcastBody(form),
    title_en: text(form, "title_en"),
    body_en: text(form, "body_en"),
    title_fr: text(form, "title_fr"),
    body_fr: text(form, "body_fr"),
    ...moreLanguages(form, ["title", "body"]),
  };

  if ([body.title_en, body.body_en, body.title_fr, body.body_fr].some((value) => value.length < 3)) {
    return { ok: false, message: t("messages.bothLanguages") };
  }

  let expected: number;

  try {
    const result = await api<{ expected_recipients: number }>("/admin/broadcasts", {
      method: "POST",
      body,
      idempotencyKey: keyFor("/admin/broadcasts", body, text(form, "form_id") || String(Date.now())),
    });
    expected = result.expected_recipients;
  } catch (error) {
    return failure(error, t("messages.failed"));
  }

  revalidatePath("/messages");

  return { ok: true, message: t("messages.queued", { count: expected }) };
}

/** Carry on with a message that stopped, from the last person it reached. */
export async function resumeBroadcast(_state: SupportResult | null, form: FormData): Promise<SupportResult> {
  const t = await getT();
  const id = text(form, "broadcast");

  if (!uuid(id)) return { ok: false, message: t("messages.failed") };

  const path = `/admin/broadcasts/${id}/resume`;
  try {
    await api(path, { method: "POST", body: {}, idempotencyKey: keyFor(path, {}, text(form, "form_id") || String(Date.now())) });
  } catch (error) {
    return failure(error, t("messages.failed"));
  }

  revalidatePath("/messages");

  return { ok: true, message: t("messages.resumed") };
}

/**
 * Support writes first to a customer (customers page, portal redesign:
 * "Chat"). Their open chat if they have one, otherwise a new one with this
 * agent; the reply goes on in the support inbox.
 */
export async function startCustomerChat(_state: SupportResult | null, form: FormData): Promise<SupportResult> {
  const t = await getT();
  const customer = String(form.get("customer") ?? "");
  const body = String(form.get("body") ?? "").trim();
  if (!/^[0-9a-f-]{36}$/i.test(customer)) return { ok: false, message: t("ops.failed") };
  if (body.length < 2) return { ok: false, message: t("cus.chatNeeded") };
  try {
    await api("/admin/support/chats/start", { method: "POST", body: { customer_id: customer, body: body.slice(0, 2000) } });
  } catch (error) {
    if (error instanceof ApiError) {
      const fields = Object.values(error.fieldErrors).flat();
      return { ok: false, message: fields.length > 0 ? fields.join(" ") : error.message };
    }
    return { ok: false, message: t("ops.failed") };
  }
  revalidatePath("/support/chats");
  return { ok: true, message: t("cus.chatSent") };
}
