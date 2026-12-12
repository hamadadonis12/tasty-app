"use server";

import { randomUUID } from "node:crypto";
import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";
import type { OfferDraft } from "./offer-form";
import type { BulkEdit, BulkResult, BulkRow, CustomerText, ReportReason } from "./portal-types";

/**
 * Writes from the portal's advanced pages: offers, reviews and the menu
 * table. Server actions, so the session token stays on this server; each
 * answers with a message for the screen instead of throwing.
 */
export type PortalResult = { ok: boolean; message: string | null };

const ID = /^[0-9a-f-]{36}$/i;

async function failure(error: unknown): Promise<PortalResult> {
  if (error instanceof ApiError) {
    const fields = Object.values(error.fieldErrors).flat();
    return { ok: false, message: fields[0] ?? error.message };
  }

  return { ok: false, message: (await getT())("common.genericFailure") };
}

async function refused(): Promise<PortalResult> {
  return { ok: false, message: (await getT())("common.genericFailure") };
}

// --- Offers --------------------------------------------------------------------

/** What customers would read for the form as it stands. Saves nothing. */
export async function previewOffer(branchId: string, draft: OfferDraft): Promise<PortalResult & { text?: CustomerText }> {
  if (!ID.test(branchId)) return refused();

  try {
    const text = await api<CustomerText>(`/owner/branches/${branchId}/offers/preview`, { method: "POST", body: draft });
    return { ok: true, message: null, text };
  } catch (error) {
    return failure(error);
  }
}

/** A new offer, or changes to one (offerId). */
export async function saveOffer(
  branchId: string,
  draft: OfferDraft,
  offerId: string | null = null,
  key: string = randomUUID(),
): Promise<PortalResult> {
  if (!ID.test(branchId) || (offerId !== null && !ID.test(offerId))) return refused();

  try {
    if (offerId === null) {
      await api(`/owner/branches/${branchId}/offers`, { method: "POST", body: draft, idempotencyKey: key });
    } else {
      await api(`/owner/branches/${branchId}/offers/${offerId}`, { method: "PATCH", body: draft });
    }
    revalidatePath("/offers");
    return { ok: true, message: (await getT())("offers.saved") };
  } catch (error) {
    return failure(error);
  }
}

/** Pause, resume or end. */
export async function setOfferState(
  branchId: string,
  offerId: string,
  state: "paused" | "active" | "stopped",
  key: string = randomUUID(),
): Promise<PortalResult> {
  if (!ID.test(branchId) || !ID.test(offerId) || !["paused", "active", "stopped"].includes(state)) return refused();

  try {
    await api(`/owner/branches/${branchId}/offers/${offerId}/state`, { method: "POST", body: { state }, idempotencyKey: key });
    revalidatePath("/offers");
    return { ok: true, message: null };
  } catch (error) {
    return failure(error);
  }
}

// --- Reviews -------------------------------------------------------------------

export async function replyToReview(branchId: string, reviewId: string, reply: string): Promise<PortalResult> {
  if (!ID.test(branchId) || !ID.test(reviewId)) return refused();

  try {
    await api(`/owner/branches/${branchId}/reviews/${reviewId}/reply`, { method: "PUT", body: { reply } });
    revalidatePath("/reviews");
    return { ok: true, message: (await getT())("reviews.replySaved") };
  } catch (error) {
    return failure(error);
  }
}

export async function removeReviewReply(branchId: string, reviewId: string): Promise<PortalResult> {
  if (!ID.test(branchId) || !ID.test(reviewId)) return refused();

  try {
    await api(`/owner/branches/${branchId}/reviews/${reviewId}/reply`, { method: "DELETE" });
    revalidatePath("/reviews");
    return { ok: true, message: null };
  } catch (error) {
    return failure(error);
  }
}

export async function reportReview(branchId: string, reviewId: string, reason: ReportReason, note: string): Promise<PortalResult> {
  if (!ID.test(branchId) || !ID.test(reviewId)) return refused();

  try {
    await api(`/owner/branches/${branchId}/reviews/${reviewId}/report`, {
      method: "POST",
      body: { reason, ...(note.trim() ? { note: note.trim() } : {}) },
    });
    revalidatePath("/reviews");
    return { ok: true, message: (await getT())("reviews.reported") };
  } catch (error) {
    return failure(error);
  }
}

// --- Menu table ----------------------------------------------------------------

type BulkAnswer = PortalResult & { result?: BulkResult };

/**
 * The API's row-by-row check comes back with a refusal too (nothing saved,
 * some rows wrong): it is read from the error, so the table can show which.
 */
function checkFrom(error: unknown): BulkResult | undefined {
  if (!(error instanceof ApiError) || !Array.isArray(error.details.rows)) return undefined;
  const summary = (error.details.summary ?? { update: 0, create: 0, unchanged: 0, problems: 0 }) as BulkResult["summary"];

  return { dry_run: false, valid: false, saved: 0, summary, rows: error.details.rows as BulkRow[] };
}

async function bulkFailure(error: unknown): Promise<BulkAnswer> {
  const result = checkFrom(error);
  return { ...(await failure(error)), ...(result ? { result } : {}) };
}

/** Changes from the table. dryRun: only the check. */
export async function saveMenuTable(
  branchId: string,
  items: BulkEdit[],
  dryRun: boolean,
  key: string = randomUUID(),
): Promise<BulkAnswer> {
  if (!ID.test(branchId) || items.length === 0) return refused();

  try {
    const result = await api<BulkResult>(`/owner/branches/${branchId}/menu/bulk`, {
      method: "PATCH",
      body: { items, dry_run: dryRun },
      idempotencyKey: key,
    });
    if (!dryRun) {
      revalidatePath("/menu");
      revalidatePath("/menu-table");
    }
    return { ok: true, message: null, result };
  } catch (error) {
    return bulkFailure(error);
  }
}

/** A spreadsheet: "file" in the form. dryRun: only the check. */
export async function importMenu(branchId: string, form: FormData, dryRun: boolean, key: string = randomUUID()): Promise<BulkAnswer> {
  const file = form.get("file");
  if (!ID.test(branchId)) return refused();
  if (!(file instanceof File) || file.size === 0) return { ok: false, message: (await getT())("menuTable.fileMissing") };

  const body = new FormData();
  body.append("file", file, file.name);
  body.append("dry_run", dryRun ? "1" : "0");

  try {
    const result = await api<BulkResult>(`/owner/branches/${branchId}/menu/import`, { method: "POST", body, idempotencyKey: key });
    if (!dryRun) {
      revalidatePath("/menu");
      revalidatePath("/menu-table");
    }
    return { ok: true, message: null, result };
  } catch (error) {
    return bulkFailure(error);
  }
}
