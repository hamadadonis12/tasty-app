"use client";

import { useEffect, useSyncExternalStore } from "react";

import { useT } from "./i18n-provider";
import {
  autoPrintSince,
  hasPrinted,
  markPrinted,
  readAutoPrint,
  shouldAutoPrint,
  subscribeAutoPrint,
  subscribePrinted,
  writeAutoPrint,
} from "@/lib/ticket-printing";

/**
 * "Print ticket" on an order's page: prints the kitchen ticket. Once this
 * browser has printed it, the button says "Reprint ticket", so a second copy
 * is a choice and not a mistake.
 */
export function PrintTicketButton({ orderId }: { orderId: string }) {
  const t = useT();
  const printedBefore = useSyncExternalStore(subscribePrinted, () => hasPrinted(orderId), () => false);

  return (
    <button
      type="button"
      onClick={() => {
        markPrinted(orderId);
        window.print();
      }}
      className="min-h-11 rounded-xl border border-black/15 bg-white px-4 text-sm font-semibold print:hidden"
    >
      {printedBefore ? t("ticket.reprint") : t("ticket.print")}
    </button>
  );
}

/**
 * The switch for printing new accepted orders by themselves, kept in this
 * browser only: it is about the printer next to this screen. For one branch
 * (branchId); with no single branch chosen it cannot be switched on.
 */
export function AutoPrintToggle({ branchId, compact = false }: { branchId: string | null; compact?: boolean }) {
  const t = useT();
  const stored = useSyncExternalStore(subscribeAutoPrint, readAutoPrint, () => null);
  const since = autoPrintSince(stored, branchId);

  // The approved design's header button: "Auto-print: on" / "off".
  if (compact) {
    return (
      <button
        type="button"
        aria-pressed={since !== null}
        disabled={!branchId}
        title={branchId ? t("ticket.autoPrintHint") : t("ticket.autoPrintOneBranch")}
        onClick={() => writeAutoPrint(since === null, branchId)}
        className="tl-btn-quiet !h-10 disabled:opacity-50 print:hidden"
      >
        {since !== null ? t("ticket.autoPrintOn") : t("ticket.autoPrintOff")}
      </button>
    );
  }

  return (
    <label className="flex min-h-11 items-center gap-2 text-sm print:hidden">
      <input
        type="checkbox"
        checked={since !== null}
        disabled={!branchId}
        onChange={(event) => writeAutoPrint(event.target.checked, branchId)}
        className="h-5 w-5"
      />
      <span>
        {t("ticket.autoPrint")}
        <span className="block text-xs text-black/65">
          {branchId ? t("ticket.autoPrintHint") : t("ticket.autoPrintOneBranch")}
        </span>
      </span>
    </label>
  );
}

type Candidate = { id: string; status: string; accepted_at?: string | null };

/** Tries per order in this tab before giving up on it (the button still works). */
const MAX_ATTEMPTS = 3;
const attempts = new Map<string, number>();

/**
 * Print a frame that holds a kitchen ticket. False when the frame shows
 * something else (an error page, a frame the browser refused) or printing
 * threw: the order is then not recorded as printed.
 */
export function printFrame(frame: HTMLIFrameElement): boolean {
  try {
    const page = frame.contentDocument;
    const win = frame.contentWindow;
    if (page === null || win === null || page.querySelector(".kitchen-ticket") === null) return false;
    win.focus();
    win.print();
    return true;
  } catch {
    return false;
  }
}

/** Tickets wait their turn: one print dialog at a time. */
let queue: Promise<unknown> = Promise.resolve();

/**
 * Print one order's kitchen ticket without leaving the page: the ticket page
 * (/ticket/{id}) loads in a hidden frame and is printed from there. Resolves
 * true once print() ran on a page that really holds the ticket; the order is
 * then remembered as printed.
 *
 * This is the one way the portal prints a ticket by itself. Automatic
 * printing calls it, accepting an order from its page calls it, and an
 * automatic accept (restaurant-ops) calls it with the order it accepted:
 *
 *   import { printOrderTicket } from "@/components/print-ticket";
 *   await printOrderTicket(order.id);
 *
 * Calls made together print one after the other. Unless { again: true }, an
 * order this browser has already printed is not printed twice.
 */
export function printOrderTicket(orderId: string, options: { again?: boolean } = {}): Promise<boolean> {
  // Already waiting or printing: the same ticket is not queued twice.
  const waiting = inFlight.get(orderId);
  if (waiting) return waiting;

  const run = queue.then(() => printNow(orderId, options.again === true)).finally(() => inFlight.delete(orderId));
  inFlight.set(orderId, run);
  queue = run.catch(() => false);
  return run;
}

const inFlight = new Map<string, Promise<boolean>>();

/** Whether this order's ticket is waiting to print or printing now. */
export function ticketWaiting(orderId: string): boolean {
  return inFlight.has(orderId);
}

/** A ticket page that never finishes loading gives up after this, so the next ticket still prints. */
const LOAD_TIMEOUT_MS = 20_000;

function printNow(orderId: string, again: boolean): Promise<boolean> {
  if (typeof document === "undefined" || !/^[0-9a-z-]{1,64}$/i.test(orderId)) return Promise.resolve(false);
  if (!again && hasPrinted(orderId)) return Promise.resolve(false);

  attempts.set(orderId, (attempts.get(orderId) ?? 0) + 1);

  return new Promise<boolean>((resolve) => {
    let finished = false;
    const frame = document.createElement("iframe");
    const finish = (printed: boolean, delay: number) => {
      if (finished) return;
      finished = true;
      clearTimeout(timer);
      if (printed) markPrinted(orderId);
      // Give the print dialog its turn before the frame goes.
      setTimeout(() => {
        frame.remove();
        resolve(printed);
      }, delay);
    };
    const timer = setTimeout(() => finish(false, 0), LOAD_TIMEOUT_MS);

    frame.style.position = "fixed";
    frame.style.width = "0";
    frame.style.height = "0";
    frame.style.border = "0";
    frame.setAttribute("aria-hidden", "true");
    frame.src = `/ticket/${orderId}`;
    // Recorded as printed only once print() has run on a page that really
    // holds the ticket: a page that failed to load (an error, a refused
    // frame) is tried again on a later refresh, a few times.
    frame.onload = () => finish(printFrame(frame), 1000);
    frame.onerror = () => finish(false, 0);
    document.body.appendChild(frame);
  });
}

/**
 * Accepting an order from the portal prints its ticket at once when
 * automatic printing is on for its branch in this browser, rather than on
 * the next refresh of the order list. Never under "All branches".
 */
export function printIfAutoPrinting(orderId: string, branchId: string | null): void {
  if (autoPrintSince(readAutoPrint(), branchId) === null) return;
  void printOrderTicket(orderId);
}

/**
 * Prints each order accepted since automatic printing was switched on, once,
 * as the order list refreshes, through printOrderTicket, so the list stays
 * where it is.
 *
 * A browser asks before printing unless it is set up for a kiosk (Chrome's
 * --kiosk-printing); the toggle's hint says so.
 */
export function AutoPrintTickets({ orders, branchId }: { orders: Candidate[]; branchId: string | null }) {
  const stored = useSyncExternalStore(subscribeAutoPrint, readAutoPrint, () => null);
  const since = autoPrintSince(stored, branchId);

  useEffect(() => {
    if (since === null) return;

    for (const order of orders) {
      if (shouldAutoPrint(order, since) && !hasPrinted(order.id) && (attempts.get(order.id) ?? 0) < MAX_ATTEMPTS) {
        void printOrderTicket(order.id);
      }
    }
  }, [orders, since]);

  return null;
}
