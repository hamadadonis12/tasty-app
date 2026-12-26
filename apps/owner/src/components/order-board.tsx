import Link from "next/link";

import { clock, money } from "@/lib/format";
import { BOARD_COLUMNS, groupForBoard, type BoardColumn } from "@/lib/order-board";
import type { Locale } from "@/lib/i18n/translate";
import { getT } from "@/lib/i18n/server";
import type { OrderLine, OrderSummary } from "@/lib/types";
import { StageActions } from "@/components/stage-actions";
import { ArrivingTicket, BoardPainted, ReadyBy, TicketTimer } from "@/components/pass-ticket";
import { Pill } from "@/components/ui";

/** The coloured dot before each lane's name: saffron new, amber cooking, basil ready, blue with the driver. */
const LANE_DOT: Record<BoardColumn, string> = {
  new: "bg-brand",
  preparing: "bg-[#e2b33c]",
  ready: "bg-success",
  out: "bg-info",
};

/** The moment each lane's clock counts from. */
function clockStart(column: BoardColumn, order: OrderSummary): string | null {
  if (column === "preparing") return order.accepted_at ?? order.placed_at;
  if (column === "ready") return order.ready_at ?? order.accepted_at ?? order.placed_at;
  return order.placed_at;
}

/**
 * The pass: live orders as paper tickets on four rails - New, Cooking, Ready,
 * With driver (portal design 2026).
 *
 * Each ticket is what a cook reads: the order number, a big clock that turns
 * amber then tomato as it runs late, the dishes as "2 × Cheese burger" with
 * options and notes under them, and one full-width button for the next step.
 * The stages come from the API with each order, as on the order's own page.
 * The chime and the waiting banner are in the shell and unchanged.
 *
 * The lanes sit side by side when there is room and scroll sideways (one lane
 * at a time on a phone) when there is not.
 */
export async function OrderBoard({
  orders,
  locale,
  lines = {},
  prepMinutes = 15,
  renderedAt = Math.floor(new Date().getTime() / 1000),
}: {
  orders: OrderSummary[];
  locale: Locale;
  /** Each order's dishes, where they could be read; without them a ticket shows the item count. */
  lines?: Record<string, OrderLine[]>;
  /** The branch's usual preparation time: where a New ticket's stepper starts, and when Cooking turns late. */
  prepMinutes?: number;
  renderedAt?: number;
}) {
  const t = await getT();
  const { columns, other, stuck } = groupForBoard(orders, renderedAt * 1000);
  const title: Record<BoardColumn, string> = {
    new: t("board.new"),
    preparing: t("board.preparing"),
    ready: t("board.ready"),
    out: t("board.out"),
  };
  const caption: Record<BoardColumn, string> = {
    new: t("pass.waiting"),
    preparing: t("pass.cooking"),
    ready: t("pass.waitingAtCounter"),
    out: t("pass.sinceOrdered"),
  };

  return (
    <>
    {stuck.length > 0 && (
      <div role="alert" className="flex flex-wrap items-center gap-3 rounded-panel border border-red-200 bg-danger-soft px-4 py-3">
        <span aria-hidden="true" className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-danger font-bold text-white">!</span>
        <div className="min-w-0 flex-1">
          <p className="text-[0.9375rem] font-bold text-danger">{t("board.stuck", { count: stuck.length })}</p>
          <p className="text-sm text-ink">{t("board.stuckDetail")}</p>
        </div>
        <ul className="flex flex-wrap gap-2">
          {stuck.map((order) => (
            <li key={order.id}>
              <Link href={`/orders/${order.id}`} className="inline-flex min-h-10 items-center rounded-control border border-red-200 bg-surface px-3 text-sm font-semibold text-danger hover:bg-danger-soft">
                {order.reference}
              </Link>
            </li>
          ))}
        </ul>
      </div>
    )}
    {/* Room under the lanes so a menu opened on the last ticket is not cut off by the sideways scroll. */}
    <section aria-label={t("board.label")} className="-mx-3 min-h-[calc(100dvh-16rem)] overflow-x-auto px-3 pb-40 sm:-mx-4 sm:px-4 lg:-mx-6 lg:px-6">
      <div className="grid snap-x snap-mandatory auto-cols-[min(86vw,20rem)] grid-flow-col gap-4 lg:auto-cols-[minmax(16.5rem,1fr)]">
        {BOARD_COLUMNS.map((column) => {
          const list = column === "preparing" ? [...columns.preparing, ...other] : columns[column];
          const headingId = `lane-${column}`;
          return (
            <section key={column} aria-labelledby={headingId} className="flex min-w-0 snap-start flex-col">
              <header className="flex items-center gap-2 px-0.5 pb-3">
                <span aria-hidden="true" className={`h-2.5 w-2.5 rounded-full ${LANE_DOT[column]}`} />
                <h2 id={headingId} className="text-base font-bold text-ink">
                  {title[column]}
                </h2>
                <span
                  className={`tl-display text-[0.9375rem] font-semibold ${column === "new" && list.length > 0 ? "text-brand-text" : "text-ink-subtle"}`}
                >
                  {list.length}
                </span>
              </header>
              <ul className="flex-1 space-y-3">
                {list.length === 0 && (
                  <li className="rounded-ticket border-[1.5px] border-dashed border-line-strong px-3 py-6 text-center text-sm text-ink-subtle">
                    {t("board.emptyColumn")}
                  </li>
                )}
                {list.map((order) => (
                  <li key={order.id}>
                    <ArrivingTicket id={order.id} pulse={column === "new"}>
                      <Ticket
                        order={order}
                        column={column}
                        lines={lines[order.id]}
                        prepMinutes={order.preparation_minutes ?? prepMinutes}
                        defaultPrep={prepMinutes}
                        renderedAt={renderedAt}
                        caption={caption[column]}
                        locale={locale}
                        t={t}
                      />
                    </ArrivingTicket>
                  </li>
                ))}
              </ul>
            </section>
          );
        })}
      </div>
      <BoardPainted />
    </section>
    </>
  );
}

function Ticket({
  order,
  column,
  lines,
  prepMinutes,
  defaultPrep,
  renderedAt,
  caption,
  locale,
  t,
}: {
  order: OrderSummary;
  column: BoardColumn;
  lines: OrderLine[] | undefined;
  prepMinutes: number;
  defaultPrep: number;
  renderedAt: number;
  caption: string;
  locale: Locale;
  t: Awaited<ReturnType<typeof getT>>;
}) {
  const pickup = order.fulfilment === "pickup";
  const here = order.driver?.stage === "atRestaurant" && column !== "out";
  const etaMinutes = order.driver?.pickup_eta_at
    ? Math.round((new Date(order.driver.pickup_eta_at).getTime() / 1000 - renderedAt) / 60)
    : null;

  return (
    <article
      aria-label={t("pass.ticketLabel", { reference: order.reference })}
      className={`tl-ticket p-4 ${column === "new" ? "border-2 border-brand" : "border border-line"}`}
    >
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0">
          <Link
            href={`/orders/${order.id}`}
            aria-label={t("board.openOrder", { reference: order.reference })}
            className="tl-display block whitespace-nowrap text-lg font-extrabold leading-tight text-ink hover:underline"
          >
            {order.reference}
          </Link>
          <p className="mt-0.5 text-sm leading-snug text-ink-muted" title={clock(order.placed_at, locale)}>
            {shortName(order.customer_name) ?? t("pass.noName")} · {pickup ? t("pass.pickup") : t("order.delivery")}
          </p>
        </div>
        <TicketTimer since={clockStart(column, order)} lane={column} prepMinutes={prepMinutes} renderedAt={renderedAt} caption={caption} />
      </div>

      {/* Cooking: when it should be ready, by the kitchen's own estimate. */}
      {column === "preparing" && order.estimated_ready_at && (
        <ReadyBy at={order.estimated_ready_at} label={clock(order.estimated_ready_at, locale)} renderedAt={renderedAt} />
      )}

      {/* Accepted but not started sits in Cooking: say so, so "Start cooking" on it reads right. */}
      {order.status === "accepted" && (
        <p className="mt-2 inline-flex rounded-full bg-warning-soft px-2.5 py-0.5 text-xs font-bold text-warning">{t("pass.notStarted")}</p>
      )}

      {/* With driver holds more than one stage (on the way, at the door): say which. */}
      {(column === "out" || order.branch) && (
        <div className="mt-2 flex flex-wrap gap-1.5">
          {column === "out" && <Pill tone="info">{order.driver?.stage_label ?? order.status_label}</Pill>}
          {order.branch && <Pill>{order.branch.name}</Pill>}
        </div>
      )}

      {/* The driver at the counter, with the code to check (Ready and Cooking). */}
      {here && order.driver?.display_name && (
        <p className="mt-2 rounded-xl bg-success-soft px-3 py-2 text-sm font-bold text-success" data-driver-here>
          {order.driver.pickup_code
            ? t("board.driverHereCode", { name: order.driver.display_name, code: order.driver.pickup_code })
            : t("board.driverHere", { name: order.driver.display_name })}
        </p>
      )}

      {lines && lines.length > 0 && (
        <>
        <div className="my-3 border-t border-dashed border-line-strong" />
        <ul className="space-y-2">
          {lines.map((line, index) => (
            <li key={index} className="text-[0.9375rem] leading-snug">
              <p className="flex gap-2">
                <span className="tl-num w-7 shrink-0 font-semibold text-ink">{line.quantity} ×</span>
                <span className="min-w-0 font-medium text-ink">{line.name}</span>
              </p>
              {((line.components ?? []).length > 0 || line.modifiers.length > 0 || line.notes) && (
                <div className="ml-9 mt-0.5 space-y-0.5 text-sm text-ink-muted">
                  {(line.components ?? []).map((component, i) => (
                    <p key={`c${i}`}>
                      {component.quantity > 1 ? `${component.quantity} × ` : ""}
                      {component.name}
                    </p>
                  ))}
                  {line.modifiers.map((modifier, i) => (
                    <p key={`m${i}`}>{modifier.name}</p>
                  ))}
                  {line.notes && (
                    <p className="rounded-sm bg-warning-soft px-1.5 py-0.5 font-medium text-ink">
                      {t("ticket.note", { note: line.notes })}
                    </p>
                  )}
                </div>
              )}
            </li>
          ))}
        </ul>
        </>
      )}

      <div className="mt-3 flex items-center justify-between gap-2 border-t border-dashed border-line-strong pt-2.5 text-sm">
        <span className="text-ink-muted">{t("common.items", { count: order.item_count })}</span>
        <span className="tl-num font-medium text-ink">{money(order.total_centimes, order.currency)}</span>
      </div>

      {order.driver?.display_name && !here && (
        <p className="mt-1 text-sm text-ink-muted">
          {order.driver.pickup_eta_at && column !== "out"
            ? etaMinutes !== null && etaMinutes > 0
              ? t("board.driverArrivesIn", { name: order.driver.display_name, minutes: etaMinutes })
              : t("pass.driverArrives", { name: order.driver.display_name, time: clock(order.driver.pickup_eta_at, locale) })
            : t("pass.driver", { name: order.driver.display_name })}
        </p>
      )}

      {order.available_stages.length > 0 && (
        <div className="mt-3">
          <StageActions
            orderId={order.id}
            stages={order.available_stages}
            layout="ticket"
            preparationMinutes={order.suggested_preparation_minutes ?? defaultPrep}
            suggested={order.suggested_preparation_minutes != null}
          />
        </div>
      )}
    </article>
  );
}

/** "Hagob S.": enough to call out at the pass, short enough for a ticket. */
function shortName(name: string | null): string | null {
  if (!name) return null;
  const [first, second] = name.trim().split(/\s+/);
  return second ? `${first} ${second[0]?.toUpperCase()}.` : first;
}
