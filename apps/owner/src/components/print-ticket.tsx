"use client";

import { useEffect, useRef, useSyncExternalStore } from "react";

import { useT } from "./i18n-provider";
import {
  autoPrintSince,
  hasPrinted,
  markPrinted,
  readAutoPrint,
  shouldAutoPrint,
  subscribeAutoPrint,
  writeAutoPrint,
} from "@/lib/ticket-printing";

/** "Print ticket" on an order's page: prints the kitchen ticket. */
export function PrintTicketButton({ orderId }: { orderId: string }) {
  const t = useT();

  return (
    <button
      type="button"
      onClick={() => {
        markPrinted(orderId);
        window.print();
      }}
      className="min-h-11 rounded-xl border border-black/15 bg-white px-4 text-sm font-semibold print:hidden"
    >
      {t("ticket.print")}
    </button>
  );
}

/**
 * The switch for printing new accepted orders by themselves, kept in this
 * browser only: it is about the printer next to this screen. For one branch
 * (branchId); with no single branch chosen it cannot be switched on.
 */
export function AutoPrintToggle({ branchId }: { branchId: string | null }) {
  const t = useT();
  const stored = useSyncExternalStore(subscribeAutoPrint, readAutoPrint, () => null);
  const since = autoPrintSince(stored, branchId);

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

/**
 * Prints each order accepted since automatic printing was switched on, once,
 * as the order list refreshes. One at a time, through a hidden frame holding
 * the order's ticket page, so the list stays where it is.
 *
 * A browser asks before printing unless it is set up for a kiosk (Chrome's
 * --kiosk-printing); the toggle's hint says so.
 */
export function AutoPrintTickets({ orders, branchId }: { orders: Candidate[]; branchId: string | null }) {
  const stored = useSyncExternalStore(subscribeAutoPrint, readAutoPrint, () => null);
  const since = autoPrintSince(stored, branchId);
  const busy = useRef(false);

  useEffect(() => {
    if (since === null || busy.current) return;

    const queue = orders
      .filter((o) => shouldAutoPrint(o, since) && !hasPrinted(o.id) && (attempts.get(o.id) ?? 0) < MAX_ATTEMPTS)
      .map((o) => o.id);
    if (queue.length === 0) return;

    busy.current = true;

    const next = () => {
      const id = queue.shift();
      if (id === undefined) {
        busy.current = false;
        return;
      }

      attempts.set(id, (attempts.get(id) ?? 0) + 1);
      const frame = document.createElement("iframe");
      frame.style.position = "fixed";
      frame.style.width = "0";
      frame.style.height = "0";
      frame.style.border = "0";
      frame.setAttribute("aria-hidden", "true");
      frame.src = `/ticket/${id}`;
      frame.onload = () => {
        // Recorded as printed only once print() has run on a page that
        // really holds the ticket: a page that failed to load (an error, a
        // refused frame) is tried again on a later refresh, a few times.
        if (printFrame(frame)) markPrinted(id);
        // Give the print dialog its turn before the frame goes.
        setTimeout(() => {
          frame.remove();
          next();
        }, 1000);
      };
      document.body.appendChild(frame);
    };

    next();
  }, [orders, since]);

  return null;
}
