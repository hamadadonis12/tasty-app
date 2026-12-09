/**
 * Kitchen ticket printing, remembered per browser.
 *
 * Whether new accepted orders print by themselves is a choice about the
 * printer beside this screen, so it is kept here rather than on the
 * account. The value is the moment it was switched on: only orders accepted
 * after it print, so turning it on does not print the whole afternoon.
 * Printed order ids are remembered (the latest 300), so a ticket prints
 * once however often the list refreshes.
 */
const AUTO_KEY = "tastylife.autoPrintTickets";
const PRINTED_KEY = "tastylife.printedTickets";
const KEEP = 300;
const EVENT = "tastylife:auto-print";

/** Statuses a kitchen still has work on; a cancelled order is not printed. */
const PRINTABLE = new Set(["accepted", "preparing", "ready"]);

function storage(): Storage | null {
  try {
    return typeof window === "undefined" ? null : window.localStorage;
  } catch {
    return null;
  }
}

/** When automatic printing was switched on (ISO), or null when it is off. */
export function readAutoPrint(): string | null {
  return storage()?.getItem(AUTO_KEY) ?? null;
}

export function writeAutoPrint(on: boolean, now: Date = new Date()): void {
  const store = storage();
  if (store === null) return;
  if (on) store.setItem(AUTO_KEY, now.toISOString());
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
}

/** Accepted (and still being worked on) after printing was switched on. */
export function shouldAutoPrint(order: { status: string; accepted_at?: string | null }, since: string): boolean {
  if (!PRINTABLE.has(order.status) || !order.accepted_at) return false;
  return Date.parse(order.accepted_at) >= Date.parse(since);
}
