"use server";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";
import type { OperationResult } from "./operations-actions";

const uuid = (value: string): boolean => /^[0-9a-f-]{36}$/i.test(value);

/**
 * "Resend invitation" (staging report, finding 2): a new set-your-password
 * link for an owner, staff member or administrator who never signed in. The
 * API retires the old link, allows three an hour per person and audits it.
 * `back` is the page to refresh afterwards.
 */
export async function resendInvitation(_state: OperationResult | null, form: FormData): Promise<OperationResult> {
  const t = await getT();
  const user = String(form.get("user") ?? "");
  const name = String(form.get("name") ?? "").trim().slice(0, 120);
  const back = String(form.get("back") ?? "");

  if (!uuid(user)) return { ok: false, message: t("ops.failed") };

  let result: { invitation_sent: boolean; mail_delivers?: boolean };

  try {
    result = await api(`/admin/accounts/${user}/resend-invitation`, { method: "POST", body: {} });
  } catch (error) {
    if (error instanceof ApiError) {
      const fields = Object.values(error.fieldErrors).flat();
      return { ok: false, message: fields.length > 0 ? fields.join(" ") : error.message };
    }
    return { ok: false, message: t("ops.failed") };
  }

  if (/^\/(restaurants|team)(\/[0-9a-f-]{36})?$/i.test(back)) revalidatePath(back);

  if (!result.invitation_sent) return { ok: false, message: t("invite.resendNotSent", { name }) };
  if (result.mail_delivers === false) return { ok: true, message: t("action.ownerNoMailService", { name }) };

  return { ok: true, message: t("invite.resent", { name }) };
}
