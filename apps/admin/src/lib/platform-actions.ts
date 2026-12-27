"use server";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";
import type { OperationResult } from "./operations-actions";

/**
 * Change the rules every portal follows (cities, team and settings page:
 * "Edit"): the refund an administrator may give without a second one, in
 * francs, and the minutes an order may wait for a driver. Audited.
 */
export async function saveRules(_state: OperationResult | null, form: FormData): Promise<OperationResult> {
  const t = await getT();
  const body: Record<string, number> = {};
  const limit = String(form.get("refund_fc") ?? "").replace(/[^0-9]/g, "");
  const minutes = String(form.get("minutes") ?? "").replace(/[^0-9]/g, "");
  if (limit !== "") body.refund_limit_minor = Number(limit) * 100;
  if (minutes !== "") body.no_driver_cancel_minutes = Number(minutes);
  if (Object.keys(body).length === 0) return { ok: false, message: t("pb.rulesNeeded") };
  try {
    await api("/admin/platform/rules", { method: "PUT", body });
  } catch (error) {
    if (error instanceof ApiError) {
      const fields = Object.values(error.fieldErrors).flat();
      return { ok: false, message: fields.length > 0 ? fields.join(" ") : error.message };
    }
    return { ok: false, message: t("ops.failed") };
  }
  revalidatePath("/platform");
  return { ok: true, message: t("pb.rulesSaved") };
}
