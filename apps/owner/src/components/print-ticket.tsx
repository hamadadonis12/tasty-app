"use client";

import { useEffect, useRef, useSyncExternalStore } from "react";

import { useT } from "./i18n-provider";
import { hasPrinted, markPrinted, readAutoPrint, shouldAutoPrint, subscribeAutoPrint, writeAutoPrint } from "@/lib/ticket-printing";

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
 * browser only: it is about the printer next to this screen.
 */
export function AutoPrintToggle() {
  const t = useT();
  const since = useSyncExternalStore(subscribeAutoPrint, readAutoPrint, () => null);

  return (
    <label className="flex min-h-11 items-center gap-2 text-sm print:hidden">
      <input
        type="checkbox"
        checked={since !== null}
        onChange={(event) => writeAutoPrint(event.target.checked)}
        className="h-5 w-5"
      />
      <span>
        {t("ticket.autoPrint")}
        <span className="block text-xs text-black/65">{t("ticket.autoPrintHint")}</span>
      </span>
    </label>
  );
}

type Candidate = { id: string; status: string; accepted_at?: string | null };

/**
 * Prints each order accepted since automatic printing was switched on, once,
 * as the order list refreshes. One at a time, through a hidden frame holding
 * the order's ticket page, so the list stays where it is.
 *
 * A browser asks before printing unless it is set up for a kiosk (Chrome's
 * --kiosk-printing); the toggle's hint says so.
 */
export function AutoPrintTickets({ orders }: { orders: Candidate[] }) {
  const since = useSyncExternalStore(subscribeAutoPrint, readAutoPrint, () => null);
  const busy = useRef(false);

  useEffect(() => {
    if (since === null || busy.current) return;

    const queue = orders.filter((o) => shouldAutoPrint(o, since) && !hasPrinted(o.id)).map((o) => o.id);
    if (queue.length === 0) return;

    busy.current = true;

    const next = () => {
      const id = queue.shift();
      if (id === undefined) {
        busy.current = false;
        return;
      }

      markPrinted(id);
      const frame = document.createElement("iframe");
      frame.style.position = "fixed";
      frame.style.width = "0";
      frame.style.height = "0";
      frame.style.border = "0";
      frame.setAttribute("aria-hidden", "true");
      frame.src = `/ticket/${id}`;
      frame.onload = () => {
        try {
          frame.contentWindow?.focus();
          frame.contentWindow?.print();
        } finally {
          // Give the print dialog its turn before the frame goes.
          setTimeout(() => {
            frame.remove();
            next();
          }, 1000);
        }
      };
      document.body.appendChild(frame);
    };

    next();
  }, [orders, since]);

  return null;
}
