"use server";

import { createHash } from "node:crypto";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";
import type { OperationResult } from "./operations-actions";
import type { PushResultRow, TestPushAnswer, TestPushState } from "./push-types";

/**
 * Push health (owner request, 13 Dec 2026): the test notification and the
 * ready-made campaigns. Server actions, so the session token stays on the
 * server; each answers in plain words.
 */

const text = (form: FormData, name: string): string => String(form.get(name) ?? "").trim();

/** "Send a test notification": to one customer or driver, by phone number (+243…) or email. */
export async function sendTestPush(_state: TestPushState | null, form: FormData): Promise<TestPushState> {
  const t = await getT();
  const app = text(form, "app") === "driver" ? "driver" : "customer";
  const who = text(form, "who").replace(/\s/g, "");

  const body: Record<string, string> = { app };
  if (/^\+[1-9][0-9]{7,14}$/.test(who)) body.phone = who;
  else if (/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(who)) body.email = who;
  else return { ok: false, message: t("push.test.badWho") };

  try {
    const answer = await api<TestPushAnswer>("/admin/push-health/test", { method: "POST", body });
    if (!answer.handed_over) {
      return { ok: false, message: t("push.test.notHandedOver", { error: answer.error ?? "" }), notificationId: answer.notification_id, results: answer.results };
    }
    return { ok: true, message: t("push.test.handedOver", { phones: answer.phones }), notificationId: answer.notification_id, results: answer.results };
  } catch (error) {
    if (error instanceof ApiError) {
      const fields = Object.values(error.fieldErrors).flat();
      return { ok: false, message: fields.length > 0 ? fields.join(" ") : error.message };
    }
    return { ok: false, message: t("ops.failed") };
  }
}

/** What the phones made of a test push so far. */
export async function testPushResults(notificationId: string): Promise<PushResultRow[]> {
  if (!/^[0-9a-f-]{36}$/i.test(notificationId)) return [];
  try {
    return (await api<{ results: PushResultRow[] }>(`/admin/push-health/test/${notificationId}`)).results;
  } catch {
    return [];
  }
}

/** Add a ready-made campaign as a draft (off until launched from its page). */
export async function addCampaignTemplate(_state: OperationResult | null, form: FormData): Promise<OperationResult> {
  const t = await getT();
  const key = text(form, "template");
  if (!/^[a-z_]+$/.test(key)) return { ok: false, message: t("ops.failed") };

  const path = `/admin/marketing/templates/${key}`;
  try {
    await api(path, { method: "POST", body: {}, idempotencyKey: createHash("sha256").update(`${path}|${Math.floor(Date.now() / 120_000)}`).digest("hex").slice(0, 64) });
  } catch (error) {
    return { ok: false, message: error instanceof ApiError ? error.message : t("ops.failed") };
  }

  revalidatePath("/marketing");
  return { ok: true, message: t("mkt.templateAdded") };
}
