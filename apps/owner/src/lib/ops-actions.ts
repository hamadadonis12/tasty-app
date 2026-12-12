"use server";

import { randomUUID } from "node:crypto";
import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";
import { ownedRestaurants, selectedBranch } from "./session";
import type { Channel, ServingTime } from "./ops-types";

/**
 * Server actions for the restaurant operations screens (opening hours per
 * channel, special days, busy and pause, automatic acceptance, menus per
 * branch). Kept apart from actions.ts, which other screens share.
 */
export type OpsResult = { ok: boolean; message: string | null; data?: unknown };

const OK: OpsResult = { ok: true, message: null };

async function failure(error: unknown): Promise<OpsResult> {
  if (error instanceof ApiError) {
    const fields = Object.values(error.fieldErrors).flat();
    return { ok: false, message: fields[0] ?? error.message };
  }

  return { ok: false, message: (await getT())("common.genericFailure") };
}

async function run(paths: string[], call: () => Promise<unknown>): Promise<OpsResult> {
  try {
    const data = await call();
    paths.forEach((path) => revalidatePath(path));
    return { ...OK, data };
  } catch (error) {
    return await failure(error);
  }
}

/** Weekly hours for one channel; an empty delivery or pickup week means "same as all orders". */
export async function saveChannelHours(
  branchId: string,
  channel: Channel,
  hours: { weekday: number; opens_at: string; closes_at: string }[],
  key: string = randomUUID(),
): Promise<OpsResult> {
  return run(["/hours"], () =>
    api(`/owner/branches/${branchId}/hours`, { method: "PUT", body: { channel, hours }, idempotencyKey: key }),
  );
}

/** Busy: +N minutes until the end of today's service. */
export async function goBusy(branchId: string, extraMinutes: number): Promise<OpsResult> {
  return run(["/hours", "/"], () =>
    api(`/owner/branches/${branchId}/busy`, { method: "PUT", body: { extra_minutes: extraMinutes } }),
  );
}

/** Pause for N minutes, or (null) for the rest of the day. */
export async function pauseBranch(branchId: string, minutes: number | null, key: string = randomUUID()): Promise<OpsResult> {
  return run(["/hours", "/"], () =>
    api(`/owner/branches/${branchId}/pause`, {
      method: "POST",
      body: minutes === null ? { until: "end_of_day" } : { minutes },
      idempotencyKey: key,
    }),
  );
}

export async function resumeBranch(branchId: string): Promise<OpsResult> {
  return run(["/hours", "/"], () => api(`/owner/branches/${branchId}/pause`, { method: "DELETE" }));
}

export async function saveSpecialDay(
  branchId: string,
  day: { date: string; channel: Channel; closed: boolean; slots: { opens_at: string; closes_at: string }[]; note: string },
  key: string = randomUUID(),
): Promise<OpsResult> {
  return run(["/hours"], () =>
    api(`/owner/branches/${branchId}/special-days`, {
      method: "POST",
      body: {
        date: day.date,
        channel: day.channel,
        closed: day.closed,
        ...(day.closed ? {} : { slots: day.slots }),
        note: day.note.trim() === "" ? null : day.note.trim(),
      },
      idempotencyKey: key,
    }),
  );
}

export async function removeSpecialDay(branchId: string, date: string, channel: Channel): Promise<OpsResult> {
  return run(["/hours"], () =>
    api(`/owner/branches/${branchId}/special-days/${date}?channel=${channel}`, { method: "DELETE" }),
  );
}

export async function saveAutoAccept(
  branchId: string,
  settings: { enabled: boolean; channels: string[]; preparation_minutes: number | null },
): Promise<OpsResult> {
  return run(["/hours"], () => api(`/owner/branches/${branchId}/auto-accept`, { method: "PUT", body: settings }));
}

export async function createMenu(branchId: string, name: string, key: string = randomUUID()): Promise<OpsResult> {
  return run(["/menus", "/menu"], () =>
    api(`/owner/branches/${branchId}/menus`, { method: "POST", body: { name }, idempotencyKey: key }),
  );
}

export async function renameMenu(branchId: string, menuId: string, name: string): Promise<OpsResult> {
  return run(["/menus", "/menu"], () =>
    api(`/owner/branches/${branchId}/menus/${menuId}`, { method: "PATCH", body: { name } }),
  );
}

export async function deleteMenu(branchId: string, menuId: string): Promise<OpsResult> {
  return run(["/menus", "/menu"], () => api(`/owner/branches/${branchId}/menus/${menuId}`, { method: "DELETE" }));
}

/** Copy a menu; forBranch moves this branch onto its own copy, keeping its prices. */
export async function copyMenu(branchId: string, menuId: string, forBranch: boolean, key: string = randomUUID()): Promise<OpsResult> {
  return run(["/menus", "/menu"], () =>
    api(`/owner/branches/${branchId}/menus/${menuId}/copy`, {
      method: "POST",
      body: { for_branch: forBranch },
      idempotencyKey: key,
    }),
  );
}

export async function assignMenu(branchId: string, menuId: string, branchIds: string[]): Promise<OpsResult> {
  return run(["/menus", "/menu"], () =>
    api(`/owner/branches/${branchId}/menus/${menuId}/branches`, { method: "PUT", body: { branch_ids: branchIds } }),
  );
}

export async function saveMenuServingTimes(branchId: string, menuId: string, windows: ServingTime[]): Promise<OpsResult> {
  return run(["/menus", "/menu"], () =>
    api(`/owner/branches/${branchId}/menus/${menuId}/serving-times`, { method: "PUT", body: { windows } }),
  );
}

/** This branch's own price for a dish; null goes back to the menu price. */
export async function setBranchPrice(branchId: string, itemId: string, priceCentimes: number | null): Promise<OpsResult> {
  return run(["/menu"], () =>
    api(`/owner/branches/${branchId}/menu/items/${itemId}/branch-price`, {
      method: "PATCH",
      body: { price_centimes: priceCentimes },
    }),
  );
}

/**
 * Orders accepted automatically in the last hour at the branch on screen
 * (restaurant ops, item 3): the kitchen rings once for each new one and
 * prints it. Null when the check failed.
 */
export async function autoAcceptedOrders(): Promise<{ branchId: string; ids: string[] } | null> {
  try {
    const branch = await selectedBranch(await ownedRestaurants());
    if (branch.id === "") return { branchId: "", ids: [] };

    const orders = await api<{ id: string }[]>(
      `/owner/branches/${branch.id}/orders?auto_accepted=1&sort=-placed_at&per_page=50`,
    );

    return { branchId: branch.id, ids: orders.map((o) => o.id) };
  } catch {
    return null;
  }
}
