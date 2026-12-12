import { shortDateTime, shortTime } from "@/lib/format";
import type { Translator } from "@/lib/i18n/translate";
import type { Locale } from "@/lib/format";
import type { OrderDetail } from "@/lib/types";

/**
 * The kitchen ticket: what a cook needs, on an 80 mm receipt printer.
 *
 * Order number and delivery or pickup in large print, the time it came in,
 * every dish with its quantity, options, combo contents and the customer's
 * note for it. No prices and no address: the kitchen cooks, the driver
 * delivers. Printed through the browser with the ticket page size in
 * globals.css; on screen it is hidden until printed.
 */
export function KitchenTicket({
  order,
  t,
  locale,
  qrSvg = null,
}: {
  order: OrderDetail;
  t: Translator;
  locale: Locale;
  /** A QR code linking to the order's page (lib/ticket-qr.ts), drawn at the foot. */
  qrSvg?: string | null;
}) {
  const pickup = order.fulfilment === "pickup";
  const items = order.items.reduce((sum, line) => sum + line.quantity, 0);

  return (
    <article className="kitchen-ticket font-mono text-[13px] leading-snug text-black" aria-label={t("ticket.label")}>
      <header className="border-b border-dashed border-black pb-2 text-center">
        {order.restaurant_name && <p className="font-bold">{order.restaurant_name}</p>}
        {order.branch_name && <p>{order.branch_name}</p>}
      </header>

      <section className="border-b border-dashed border-black py-2 text-center">
        <p className="text-2xl font-bold tracking-wide">{order.reference}</p>
        <p className="mt-1 text-xl font-bold uppercase">{pickup ? t("ticket.pickup") : t("ticket.delivery")}</p>
        <p className="mt-1">{t("ticket.placed", { time: shortDateTime(order.placed_at, locale) })}</p>
        {order.accepted_at && <p>{t("ticket.accepted", { time: shortTime(order.accepted_at, locale) })}</p>}
        {order.customer_name && <p>{t("ticket.customer", { name: order.customer_name })}</p>}
      </section>

      <ol className="py-2">
        {order.items.map((line, index) => (
          <li key={index} className="border-b border-dotted border-black/60 py-1.5 last:border-b-0">
            <p className="text-[15px] font-bold">
              {line.quantity} × {line.name}
            </p>
            {(line.components ?? []).map((component, i) => (
              <p key={`c${i}`} className="pl-4">
                – {component.quantity > 1 ? `${component.quantity} × ` : ""}
                {component.name}
              </p>
            ))}
            {line.modifiers.map((modifier, i) => (
              <p key={`m${i}`} className="pl-4">
                + {modifier.name}
              </p>
            ))}
            {line.notes && <p className="mt-0.5 pl-4 font-bold">{t("ticket.note", { note: line.notes })}</p>}
          </li>
        ))}
      </ol>

      <footer className="border-t border-dashed border-black pt-2 text-center">
        <p>{t("ticket.itemCount", { count: items })}</p>
        {qrSvg && (
          <figure className="mx-auto my-2 w-[28mm]" aria-label={t("ticket.qr")}>
            {/* Made by the qrcode library from the order's link: no outside markup. */}
            <div className="ticket-qr [&>svg]:h-auto [&>svg]:w-full" dangerouslySetInnerHTML={{ __html: qrSvg }} />
            <figcaption className="mt-1 text-[11px]">
              {t("ticket.qrHint")} · {order.reference}
            </figcaption>
          </figure>
        )}
        <p className="text-[11px]">{t("ticket.printed", { time: shortDateTime(new Date().toISOString(), locale) })}</p>
      </footer>
    </article>
  );
}
