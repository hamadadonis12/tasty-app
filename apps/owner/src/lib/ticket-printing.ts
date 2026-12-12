/**
 * Kitchen ticket printing, remembered per browser.
 *
 * Whether new accepted orders print by themselves is a choice about the
 * printer beside this screen, so it is kept here rather than on the
 * account. The value is the moment it was switched on, and for which branch:
 * only orders accepted after it print, so turning it on does not print the
 * whole afternoon, and only that branch's, so choosing "All branches" never
 * sends other kitchens' tickets to this printer (review of PR #51).
 * Printed order ids are remembered (the latest 300), so a ticket prints
 * once however often the list refreshes.
 */
const AUTO_KEY = "tastylife.autoPrintTickets";
const PRINTED_KEY = "tastylife.printedTickets";
const KEEP = 300;
const EVENT = "tastylife:auto-print";
const PRINTED_EVENT = "tastylife:ticket-printed";

/** Statuses a kitchen still has work on; a cancelled order is not printed. */
const PRINTABLE = new Set(["accepted", "preparing", "ready"]);

function storage(): Storage | null {
  try {
    return typeof window === "undefined" ? null : window.localStorage;
  } catch {
    return null;
  }
}

/** The stored switch as text (read with autoPrintSince), or null when it is off. */
export function readAutoPrint(): string | null {
  return storage()?.getItem(AUTO_KEY) ?? null;
}

/**
 * When printing was switched on for this branch (ISO), or null: off, on for
 * another branch, or no single branch chosen.
 */
export function autoPrintSince(stored: string | null, branchId: string | null): string | null {
  if (stored === null || !branchId) return null;
  try {
    const value: unknown = JSON.parse(stored);
    if (typeof value !== "object" || value === null) return null;
    const { since, branch } = value as { since?: unknown; branch?: unknown };
    return typeof since === "string" && branch === branchId ? since : null;
  } catch {
    // An older switch kept no branch: treated as off until switched on again.
    return null;
  }
}

export function writeAutoPrint(on: boolean, branchId: string | null, now: Date = new Date()): void {
  const store = storage();
  if (store === null) return;
  if (on && branchId) store.setItem(AUTO_KEY, JSON.stringify({ since: now.toISOString(), branch: branchId }));
  else store.removeItem(AUTO_KEY);
  window.dispatchEvent(new Event(EVENT));
}

export function subscribeAutoPrint(callback: () => void): () => void {
  const onStorage = (event: StorageEvent) => {
    if (event.key === AUTO_KEY) callback();
  };
  window.addEventListener(EVENT, callback);
  window.addEventListener("storage", onStorage);
  return () => {
    window.removeEventListener(EVENT, callback);
    window.removeEventListener("storage", onStorage);
  };
}

function printed(): string[] {
  try {
    const value = JSON.parse(storage()?.getItem(PRINTED_KEY) ?? "[]");
    return Array.isArray(value) ? value.filter((v): v is string => typeof v === "string") : [];
  } catch {
    return [];
  }
}

export function hasPrinted(orderId: string): boolean {
  return printed().includes(orderId);
}

export function markPrinted(orderId: string): void {
  const list = printed().filter((id) => id !== orderId);
  list.push(orderId);
  storage()?.setItem(PRINTED_KEY, JSON.stringify(list.slice(-KEEP)));
  if (typeof window !== "undefined") window.dispatchEvent(new Event(PRINTED_EVENT));
}

/** For "Print ticket" to become "Reprint ticket" as soon as it has printed. */
export function subscribePrinted(callback: () => void): () => void {
  const onStorage = (event: StorageEvent) => {
    if (event.key === PRINTED_KEY) callback();
  };
  window.addEventListener(PRINTED_EVENT, callback);
  window.addEventListener("storage", onStorage);
  return () => {
    window.removeEventListener(PRINTED_EVENT, callback);
    window.removeEventListener("storage", onStorage);
  };
}

/** Accepted (and still being worked on) after printing was switched on. */
export function shouldAutoPrint(order: { status: string; accepted_at?: string | null }, since: string): boolean {
  if (!PRINTABLE.has(order.status) || !order.accepted_at) return false;
  return Date.parse(order.accepted_at) >= Date.parse(since);
}
