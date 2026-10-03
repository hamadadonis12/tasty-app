"use server";

import { randomUUID } from "node:crypto";
import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { chooseBranch } from "./session";

export type ActionResult = { ok: boolean; message: string | null };

const OK: ActionResult = { ok: true, message: null };

function failure(error: unknown): ActionResult {
  if (error instanceof ApiError) {
    const fields = Object.values(error.fieldErrors).flat();
    return { ok: false, message: fields[0] ?? error.message };
  }

  return { ok: false, message: "Something went wrong. Please try again." };
}

export async function switchBranch(branchId: string): Promise<void> {
  await chooseBranch(branchId);
  revalidatePath("/", "layout");
}

/**
 * Move an order to its next stage.
 *
 * The allowed stages come from the backend on each order; this sends one of
 * them. Which transitions exist, and which belong to the kitchen rather than
 * to the driver, is the server's decision - a portal that decided for itself
 * would let a branch mark food delivered that never left the counter.
 */
export async function advanceOrder(orderId: string, toStatus: string): Promise<ActionResult> {
  try {
    await api(`/owner/orders/${orderId}/stage`, {
      method: "POST",
      body: { to_status: toStatus },
      idempotencyKey: randomUUID(),
    });

    revalidatePath("/orders");
    revalidatePath(`/orders/${orderId}`);
    revalidatePath("/");

    return OK;
  } catch (error) {
    return failure(error);
  }
}

/**
 * Availability is applied immediately.
 *
 * Running out of something is the one edit that cannot wait behind a Save
 * button: the longer it takes, the more orders arrive for food that is gone.
 */
export async function setAvailability(
  branchId: string,
  itemId: string,
  availability: string,
): Promise<ActionResult> {
  try {
    await api(`/owner/branches/${branchId}/menu/items/${itemId}/availability`, {
      method: "PATCH",
      body: { availability },
    });

    revalidatePath("/menu");

    return OK;
  } catch (error) {
    return failure(error);
  }
}

export async function setInventory(
  branchId: string,
  itemId: string,
  stockCount: number | null,
  lowStockThreshold: number | null,
): Promise<ActionResult> {
  try {
    await api(`/owner/branches/${branchId}/menu/items/${itemId}/inventory`, {
      method: "PATCH",
      body: { stock_count: stockCount, low_stock_threshold: lowStockThreshold },
    });

    revalidatePath("/menu");

    return OK;
  } catch (error) {
    return failure(error);
  }
}

/**
 * A name or a price change, behind Save.
 *
 * Unlike availability, these are deliberate edits that a half-finished keypress
 * must not publish. Nothing leaves the browser until Save is pressed.
 */
export async function saveItem(
  branchId: string,
  itemId: string,
  values: { name?: string; description?: string; price_centimes?: number },
): Promise<ActionResult> {
  try {
    await api(`/owner/branches/${branchId}/menu/items/${itemId}`, {
      method: "PATCH",
      body: values,
    });

    revalidatePath("/menu");

    return OK;
  } catch (error) {
    return failure(error);
  }
}

export async function saveHours(
  branchId: string,
  hours: { weekday: number; opens_at: string; closes_at: string }[],
): Promise<ActionResult> {
  try {
    await api(`/owner/branches/${branchId}/hours`, {
      method: "PUT",
      body: { hours },
      idempotencyKey: randomUUID(),
    });

    revalidatePath("/hours");

    return OK;
  } catch (error) {
    return failure(error);
  }
}

export async function closeBranch(
  branchId: string,
  reason: string,
  minutes: number,
): Promise<ActionResult> {
  try {
    await api(`/owner/branches/${branchId}/closures`, {
      method: "POST",
      body: { reason, minutes },
      idempotencyKey: randomUUID(),
    });

    revalidatePath("/hours");
    revalidatePath("/");

    return OK;
  } catch (error) {
    return failure(error);
  }
}

export async function endClosure(branchId: string, closureId: string): Promise<ActionResult> {
  try {
    await api(`/owner/branches/${branchId}/closures/${closureId}/end`, { method: "POST" });

    revalidatePath("/hours");
    revalidatePath("/");

    return OK;
  } catch (error) {
    return failure(error);
  }
}
