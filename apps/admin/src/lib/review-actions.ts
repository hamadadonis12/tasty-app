"use server";

import { createHash } from "node:crypto";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";
import type { MessageKey } from "./i18n/messages";
import type { OperationResult } from "./operations-actions";

/**
 * The review queues added in the admin design close-out: restaurant offers
 * waiting for approval (and whether new ones must wait), reviews a
 * restaurant reported, and TastyLife's say on a branch accepting orders by
 * itself. Same contract as the other action files: the token stays on the
 * server, and each returns a sentence rather than throwing.
 */

const text = (form: FormData, name: string): string => String(form.get(name) ?? "").trim();
const uuid = (value: string): boolean => /^[0-9a-f-]{36}$/i.test(value);

async function send(path: string, method: string, body: unknown, success: MessageKey, revalidate: string[], idempotent = false): Promise<OperationResult> {
  const t = await getT();

  try {
    const window = Math.floor(Date.now() / 120_000);
    const key = createHash("sha256").update(`${path}|${JSON.stringify(body)}|${window}`).digest("hex").slice(0, 64);
    await api(path, { method, body, ...(idempotent ? { idempotencyKey: key } : {}) });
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

async function refuse(key: MessageKey): Promise<OperationResult> {
  return { ok: false, message: (await getT())(key) };
}

/** Approve or reject a restaurant offer; a rejection needs a reason the restaurant reads. */
export async function reviewOffer(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "offer");
  const decision = text(form, "decision");
  const note = text(form, "note");
  if (!uuid(id) || (decision !== "approve" && decision !== "reject")) return refuse("ops.failed");
  if (decision === "reject" && note === "") return refuse("offers.reasonNeeded");

  return send(
    `/admin/offers/${id}/review`,
    "POST",
    { decision, note: note || null },
    decision === "approve" ? "offers.approved" : "offers.rejected",
    ["/offers", "/"],
    true,
  );
}

/** Whether new restaurant offers wait for an administrator before customers see them. */
export async function setOfferApproval(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  return send("/admin/offers/settings", "PUT", { require_approval: text(form, "require_approval") === "1" }, "offers.settingSaved", ["/offers"]);
}

/** A reported review: hide it (with the reason code) or keep it published. */
export async function decideReportedReview(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "rating");
  const decision = text(form, "decision");
  if (!uuid(id) || (decision !== "hide" && decision !== "keep")) return refuse("ops.failed");
  const code = text(form, "moderation_code");
  if (decision === "hide" && code === "") return refuse("reviews.codeNeeded");

  return send(
    `/admin/ratings/${id}/moderation`,
    "POST",
    decision === "hide" ? { status: "hidden", moderation_code: code } : { status: "published", moderation_code: null },
    decision === "hide" ? "reviews.hidden" : "reviews.kept",
    ["/reviews", "/catalogue", "/"],
  );
}

/**
 * TastyLife's choice for a branch accepting orders by itself: always on,
 * always off, or the restaurant's own choice ("owner").
 */
export async function setBranchAutoAccept(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const branch = text(form, "branch");
  const restaurant = text(form, "restaurant");
  const choice = text(form, "override");
  if (!uuid(branch) || !["on", "off", "owner"].includes(choice)) return refuse("ops.failed");
  const note = text(form, "note");

  return send(
    `/admin/branches/${branch}/auto-accept`,
    "PUT",
    { override: choice === "owner" ? null : choice, note: note || null },
    "autoAccept.saved",
    uuid(restaurant) ? [`/restaurants/${restaurant}`] : [],
  );
}
