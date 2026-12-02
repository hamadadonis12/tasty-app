"use server";

import { randomUUID } from "node:crypto";
import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";
import { chooseBranch, ownedRestaurants, selectedBranch } from "./session";
import type { OrderSummary } from "./types";

export type ActionResult = { ok: boolean; message: string | null };

const OK: ActionResult = { ok: true, message: null };

async function failure(error: unknown): Promise<ActionResult> {
  if (error instanceof ApiError) {
    const fields = Object.values(error.fieldErrors).flat();
    return { ok: false, message: fields[0] ?? error.message };
  }

  return { ok: false, message: (await getT())("common.genericFailure") };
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
/**
 * Move an order to the next stage, or cancel it.
 *
 * A cancellation carries the reason the customer is told. The API has always
 * required one, and the portal used to send none - so "Cancel order" failed
 * every time it was pressed.
 */
export async function advanceOrder(
  orderId: string,
  toStatus: string,
  cancel?: { code: string; note?: string },
  key: string = randomUUID(),
): Promise<ActionResult> {
  try {
    await api(`/owner/orders/${orderId}/stage`, {
      method: "POST",
      // A cancellation names a reason from the fixed list the customer is
      // shown translated; the note stays with the restaurant (audit NF-026).
      body:
        cancel === undefined
          ? { to_status: toStatus }
          : { to_status: toStatus, reason_code: cancel.code, ...(cancel.note ? { reason: cancel.note } : {}) },
      // Made in the browser, once per tap, so a retried or doubled request is
      // recognised as the same one (audit NF-123).
      idempotencyKey: key,
    });

    revalidatePath("/orders");
    revalidatePath(`/orders/${orderId}`);
    revalidatePath("/");

    return OK;
  } catch (error) {
    return await failure(error);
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
    return await failure(error);
  }
}

/**
 * Set a stock count.
 *
 * Sends the count the owner was looking at, so a save cannot quietly hand
 * back portions sold in the meantime (audit G-172). When that happens the
 * new count comes back with the refusal and the row shows it.
 */
export async function setInventory(
  branchId: string,
  itemId: string,
  stockCount: number | null,
  lowStockThreshold: number | null,
  expectedStockCount: number | null,
): Promise<ActionResult & { currentStockCount?: number | null }> {
  try {
    await api(`/owner/branches/${branchId}/menu/items/${itemId}/inventory`, {
      method: "PATCH",
      body: {
        stock_count: stockCount,
        low_stock_threshold: lowStockThreshold,
        expected_stock_count: expectedStockCount,
      },
    });

    revalidatePath("/menu");

    return OK;
  } catch (error) {
    if (error instanceof ApiError && error.code === "STOCK_CHANGED") {
      const current = error.details.current_stock_count;
      return { ok: false, message: error.message, currentStockCount: typeof current === "number" ? current : null };
    }

    return await failure(error);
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
    return await failure(error);
  }
}

export async function saveHours(
  branchId: string,
  hours: { weekday: number; opens_at: string; closes_at: string }[],
  key: string = randomUUID(),
): Promise<ActionResult> {
  try {
    await api(`/owner/branches/${branchId}/hours`, {
      method: "PUT",
      body: { hours },
      idempotencyKey: key,
    });

    revalidatePath("/hours");

    return OK;
  } catch (error) {
    return await failure(error);
  }
}

export async function closeBranch(
  branchId: string,
  reason: string,
  minutes: number,
  key: string = randomUUID(),
): Promise<ActionResult> {
  try {
    await api(`/owner/branches/${branchId}/closures`, {
      method: "POST",
      body: { reason, minutes },
      idempotencyKey: key,
    });

    revalidatePath("/hours");
    revalidatePath("/");

    return OK;
  } catch (error) {
    return await failure(error);
  }
}

export async function endClosure(branchId: string, closureId: string, key: string = randomUUID()): Promise<ActionResult> {
  try {
    await api(`/owner/branches/${branchId}/closures/${closureId}/end`, { method: "POST", idempotencyKey: key });

    revalidatePath("/hours");
    revalidatePath("/");

    return OK;
  } catch (error) {
    return await failure(error);
  }
}

/** A new order the kitchen has not accepted yet, as the live alert shows it. */
export type PendingOrder = {
  id: string;
  reference: string;
  item_count: number;
  total_centimes: number;
  currency?: string;
};

/**
 * Orders waiting to be accepted at the branch on screen.
 *
 * Polled by the live alert every few seconds. `null` means the check itself
 * failed (a network blip, an expired session) - the alert keeps what it last
 * knew rather than announcing that every order vanished.
 */
export async function pendingOrders(): Promise<PendingOrder[] | null> {
  try {
    const branch = await selectedBranch(await ownedRestaurants());

    if (branch.id === "") return [];

    const orders = await api<OrderSummary[]>(
      `/owner/branches/${branch.id}/orders?status=placed&sort=placed_at&per_page=50`,
    );

    return orders.map(({ id, reference, item_count, total_centimes, currency }) => ({
      id,
      reference,
      item_count,
      total_centimes,
      currency,
    }));
  } catch {
    return null;
  }
}
