"use server";

import { randomUUID } from "node:crypto";
import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";
import { chooseBranch, ownedRestaurants, selectedBranch } from "./session";
import type { OrderSummary } from "./types";

/**
 * `fields` carries the API's message for each field it refused, so a form
 * can show each one beside its own box (staging report, items 13 and 14).
 */
export type ActionResult = { ok: boolean; message: string | null; fields?: Record<string, string[]> };

const OK: ActionResult = { ok: true, message: null };

async function failure(error: unknown): Promise<ActionResult> {
  if (error instanceof ApiError) {
    const fields = Object.values(error.fieldErrors).flat();
    return { ok: false, message: fields[0] ?? error.message, fields: error.fieldErrors };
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
  /**
   * "Accept, ready in 25 minutes": the API has always taken it on this call
   * (close-out) and moves the customer's arrival window with it. Sent only
   * when the kitchen chose it, on the ticket's stepper.
   */
  preparationMinutes?: number,
): Promise<ActionResult> {
  try {
    await api(`/owner/orders/${orderId}/stage`, {
      method: "POST",
      // A cancellation names a reason from the fixed list the customer is
      // shown translated; the note stays with the restaurant (audit NF-026).
      body:
        cancel === undefined
          ? { to_status: toStatus, ...(preparationMinutes ? { preparation_minutes: preparationMinutes } : {}) }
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
  values: { name?: string; description?: string; price_centimes?: number; compare_at_centimes?: number | null },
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

/**
 * Restaurants build their own menu (audit NF-126). The API has always
 * allowed it; the portal had no way to add a category, a dish or a photo,
 * so every change went through TastyLife staff.
 */
export async function createCategory(branchId: string, name: string, menuId?: string): Promise<ActionResult> {
  try {
    // On the menu shown (restaurant ops, item 4); without one, the branch's first.
    await api(`/owner/branches/${branchId}/menu/categories`, {
      method: "POST",
      body: menuId ? { name, menu_id: menuId } : { name },
    });
    revalidatePath("/menu");
    return OK;
  } catch (error) {
    return await failure(error);
  }
}

export async function renameCategory(branchId: string, categoryId: string, name: string): Promise<ActionResult> {
  try {
    await api(`/owner/branches/${branchId}/menu/categories/${categoryId}`, { method: "PATCH", body: { name } });
    revalidatePath("/menu");
    return OK;
  } catch (error) {
    return await failure(error);
  }
}

/** Remove a category with no dishes left (staging report, item 17). */
export async function deleteCategory(branchId: string, categoryId: string): Promise<ActionResult> {
  try {
    await api(`/owner/branches/${branchId}/menu/categories/${categoryId}`, { method: "DELETE" });
    revalidatePath("/menu");
    return OK;
  } catch (error) {
    return await failure(error);
  }
}

export async function createItem(
  branchId: string,
  values: { category_id: string; name: string; description?: string; price_centimes: number },
): Promise<ActionResult> {
  try {
    await api(`/owner/branches/${branchId}/menu/items`, { method: "POST", body: values });
    revalidatePath("/menu");
    return OK;
  } catch (error) {
    return await failure(error);
  }
}

/** Take a dish's photo off (staging report, S15). */
export async function removeItemPhoto(branchId: string, itemId: string): Promise<ActionResult> {
  try {
    await api(`/owner/branches/${branchId}/menu/items/${itemId}/image`, { method: "DELETE" });
    revalidatePath("/menu");
    revalidatePath("/menu-table");
    return OK;
  } catch (error) {
    return await failure(error);
  }
}

export async function uploadItemPhoto(branchId: string, itemId: string, form: FormData): Promise<ActionResult> {
  try {
    const file = form.get("image");
    if (!(file instanceof File) || file.size === 0) {
      return { ok: false, message: (await getT())("menu.photoMissing") };
    }

    const body = new FormData();
    body.append("image", file, file.name);
    await api(`/owner/branches/${branchId}/menu/items/${itemId}/image`, { method: "POST", body });
    revalidatePath("/menu");
    return OK;
  } catch (error) {
    return await failure(error);
  }
}

/**
 * Staff management (audit NF-125): the API supported it, the portal had no
 * screen, so owners could not give a cashier their own sign-in.
 */
export async function addStaff(
  restaurantId: string,
  values: { name: string; email: string; branch_ids: string[] },
): Promise<ActionResult> {
  try {
    await api(`/owner/restaurants/${restaurantId}/staff`, {
      method: "POST",
      body: { ...values, role: "staff" },
    });
    revalidatePath("/staff");
    return OK;
  } catch (error) {
    return await failure(error);
  }
}

export async function setStaffBranches(restaurantId: string, memberId: string, branchIds: string[]): Promise<ActionResult> {
  try {
    await api(`/owner/restaurants/${restaurantId}/staff/${memberId}`, {
      method: "PATCH",
      body: branchIds.length === 0 ? { branch_ids: [], all_branches: true } : { branch_ids: branchIds },
    });
    revalidatePath("/staff");
    return OK;
  } catch (error) {
    return await failure(error);
  }
}

/** Send a staff member's invitation again (they have not signed in yet). */
export async function resendStaffInvitation(restaurantId: string, memberId: string): Promise<ActionResult> {
  try {
    await api(`/owner/restaurants/${restaurantId}/staff/${memberId}/resend-invitation`, { method: "POST" });
    return OK;
  } catch (error) {
    return await failure(error);
  }
}

export async function removeStaff(restaurantId: string, memberId: string): Promise<ActionResult> {
  try {
    await api(`/owner/restaurants/${restaurantId}/staff/${memberId}`, { method: "DELETE" });
    revalidatePath("/staff");
    return OK;
  } catch (error) {
    return await failure(error);
  }
}

/** Option groups and extras (audit NF-027), and removing a dish for good. */
async function menuWrite(path: string, method: string, body?: unknown): Promise<ActionResult> {
  try {
    await api(path, { method, ...(body === undefined ? {} : { body }) });
    revalidatePath("/menu");
    return OK;
  } catch (error) {
    return await failure(error);
  }
}

export async function createOptionGroup(
  branchId: string,
  itemId: string,
  values: { name: string; required: boolean; min_select: number; max_select: number },
): Promise<ActionResult> {
  return menuWrite(`/owner/branches/${branchId}/menu/items/${itemId}/option-groups`, "POST", values);
}

export async function updateOptionGroup(
  branchId: string,
  groupId: string,
  values: { name?: string; required?: boolean; min_select?: number; max_select?: number },
): Promise<ActionResult> {
  return menuWrite(`/owner/branches/${branchId}/menu/option-groups/${groupId}`, "PATCH", values);
}

export async function deleteOptionGroup(branchId: string, groupId: string): Promise<ActionResult> {
  return menuWrite(`/owner/branches/${branchId}/menu/option-groups/${groupId}`, "DELETE");
}

export async function createOption(
  branchId: string,
  groupId: string,
  values: { name: string; price_delta_centimes: number },
): Promise<ActionResult> {
  return menuWrite(`/owner/branches/${branchId}/menu/option-groups/${groupId}/options`, "POST", values);
}

export async function updateOption(
  branchId: string,
  optionId: string,
  values: { name?: string; price_delta_centimes?: number },
): Promise<ActionResult> {
  return menuWrite(`/owner/branches/${branchId}/menu/options/${optionId}`, "PATCH", values);
}

export async function deleteOption(branchId: string, optionId: string): Promise<ActionResult> {
  return menuWrite(`/owner/branches/${branchId}/menu/options/${optionId}`, "DELETE");
}

export async function deleteItem(branchId: string, itemId: string): Promise<ActionResult> {
  return menuWrite(`/owner/branches/${branchId}/menu/items/${itemId}`, "DELETE");
}

/**
 * Busy mode (audit G-131): add minutes to the preparation time for a while.
 * Customers see the longer wait before they order; it ends by itself.
 */
export async function setBusy(branchId: string, extraMinutes: number, forMinutes: number): Promise<ActionResult> {
  try {
    await api(`/owner/branches/${branchId}/busy`, {
      method: "PUT",
      body: { extra_minutes: extraMinutes, for_minutes: forMinutes },
    });
    revalidatePath("/hours");
    revalidatePath("/");
    return OK;
  } catch (error) {
    return await failure(error);
  }
}

export async function endBusy(branchId: string): Promise<ActionResult> {
  try {
    await api(`/owner/branches/${branchId}/busy`, { method: "DELETE" });
    revalidatePath("/hours");
    revalidatePath("/");
    return OK;
  } catch (error) {
    return await failure(error);
  }
}

/**
 * Take an item off an order after it ran out (audit G-131). The API
 * recomputes the totals, records any refund owed and tells the customer.
 */
export async function adjustOrder(
  orderId: string,
  orderItemId: string,
  quantity: number,
  reason: string,
  note: string,
  key: string = randomUUID(),
): Promise<ActionResult> {
  try {
    await api(`/owner/orders/${orderId}/adjustments`, {
      method: "POST",
      body: { order_item_id: orderItemId, quantity, reason, ...(note.trim() ? { note: note.trim() } : {}) },
      idempotencyKey: key,
    });
    revalidatePath(`/orders/${orderId}`);
    revalidatePath("/orders");
    return OK;
  } catch (error) {
    return await failure(error);
  }
}

/** The restaurant's description and cuisine (audit G-120). */
export async function saveProfile(restaurantId: string, description: string, cuisine: string): Promise<ActionResult> {
  try {
    await api(`/owner/restaurants/${restaurantId}/profile`, {
      method: "PATCH",
      body: { description: description.trim() || null, cuisine: cuisine.trim() || null },
    });
    revalidatePath("/setup");
    return OK;
  } catch (error) {
    return await failure(error);
  }
}

export type NewBranch = {
  name: string;
  address: string;
  city: string;
  lat: number;
  lng: number;
  contact_phone?: string;
  preparation_minutes?: number;
};

/** A new branch, placed on the map by its position (audit G-120). */
export async function addBranch(restaurantId: string, branch: NewBranch, key: string = randomUUID()): Promise<ActionResult> {
  try {
    await api(`/owner/restaurants/${restaurantId}/branches`, { method: "POST", body: branch, idempotencyKey: key });
    revalidatePath("/", "layout");
    return OK;
  } catch (error) {
    return await failure(error);
  }
}

/** The checklist is done: ask TastyLife to switch the restaurant on. */
export async function submitSetup(restaurantId: string): Promise<ActionResult> {
  try {
    await api(`/owner/restaurants/${restaurantId}/setup/submit`, { method: "POST" });
    revalidatePath("/setup");
    return OK;
  } catch (error) {
    return await failure(error);
  }
}

export type ApplicationForm = {
  restaurant_name: string;
  contact_name: string;
  email: string;
  phone: string;
  city: string;
  address: string;
  cuisine?: string;
  branch_count?: number;
  message?: string;
};

/**
 * The public "join TastyLife" form (audit G-120). Sent without a session (an
 * empty token): it creates an application for an administrator to review,
 * nothing more.
 */
export async function applyToJoin(form: ApplicationForm): Promise<ActionResult> {
  try {
    await api(`/restaurant-applications`, { method: "POST", body: form, token: "" });
    return OK;
  } catch (error) {
    return await failure(error);
  }
}


/** The top bar's search (portal redesign, Dec 2026): orders and dishes of the branch on screen. */
export type OwnerSearch = {
  orders: { id: string; reference: string; customer: string | null; status: string; placed_at: string | null }[];
  dishes: { id: string; name: string; category: string | null }[];
};

export async function searchPortal(branch: string, q: string): Promise<OwnerSearch> {
  if (q.trim().length < 2) return { orders: [], dishes: [] };
  try {
    return await api<OwnerSearch>(`/owner/branches/${encodeURIComponent(branch)}/search?q=${encodeURIComponent(q.trim())}`);
  } catch {
    return { orders: [], dishes: [] };
  }
}

/** Ask TastyLife for another driver on this order ("Change" beside the driver). */
export async function askAnotherDriver(orderId: string, reason: string, note: string): Promise<ActionResult> {
  try {
    await api(`/owner/orders/${orderId}/driver-change`, { method: "POST", body: { reason, note: note.trim() === "" ? null : note.trim() } });
    return OK;
  } catch (error) {
    return await failure(error);
  }
}
