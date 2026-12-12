/**
 * The kitchen print hook (restaurant ops, item 3).
 *
 * printOrderTicket prints one order's kitchen ticket through a hidden frame
 * holding its ticket page, once: an order already printed in this browser
 * is skipped. Orders accepted automatically are sent here as they arrive.
 * closeout/restaurant-portal-advanced may bring its own printOrderTicket;
 * this is the same small interface, so either can stand in for the other.
 *
 * Browser-only. Kept free of React so the arrival logic below can be tested
 * with plain Node.
 */
import { hasPrinted, markPrinted } from "./ticket-printing.ts";

let queue: Promise<unknown> = Promise.resolve();

/** True when the ticket went to the printer (or had already). */
export function printOrderTicket(orderId: string): Promise<boolean> {
  if (hasPrinted(orderId)) return Promise.resolve(true);

  // One at a time, so two arrivals do not fight over the print dialog.
  const job = queue.then(
    () =>
      new Promise<boolean>((resolve) => {
        const frame = document.createElement("iframe");
        frame.style.position = "fixed";
        frame.style.width = "0";
        frame.style.height = "0";
        frame.style.border = "0";
        frame.setAttribute("aria-hidden", "true");
        frame.src = `/ticket/${orderId}`;
        frame.onload = () => {
          let printed = false;
          try {
            const page = frame.contentDocument;
            const win = frame.contentWindow;
            if (page !== null && win !== null && page.querySelector(".kitchen-ticket") !== null) {
              win.focus();
              win.print();
              printed = true;
            }
          } catch {
            printed = false;
          }
          if (printed) markPrinted(orderId);
          setTimeout(() => {
            frame.remove();
            resolve(printed);
          }, 1000);
        };
        document.body.appendChild(frame);
      }),
  );
  queue = job.catch(() => undefined);

  return job;
}

/**
 * Orders accepted automatically that this screen has not seen yet.
 *
 * The first look only learns what is there (nothing rings for orders
 * accepted before the page opened); after that each new id is fresh once -
 * the kitchen hears one chime per order, not a repeating alarm, because
 * nobody needs to press Accept.
 */
export function arrivals(seen: Set<string> | null, ids: string[]): { seen: Set<string>; fresh: string[] } {
  if (seen === null) return { seen: new Set(ids), fresh: [] };

  const fresh = ids.filter((id) => !seen.has(id));
  const next = new Set(seen);
  fresh.forEach((id) => next.add(id));

  return { seen: next, fresh };
}
