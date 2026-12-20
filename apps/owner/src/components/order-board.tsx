import Link from "next/link";

import { money, shortTime } from "@/lib/format";
import { BOARD_COLUMNS, groupForBoard, type BoardColumn } from "@/lib/order-board";
import type { Locale } from "@/lib/i18n/translate";
import { getT } from "@/lib/i18n/server";
import type { OrderLine, OrderSummary } from "@/lib/types";
import { StageActions } from "@/components/stage-actions";
import { ArrivingTicket, BoardPainted, ReadyBy, TicketTimer } from "@/components/pass-ticket";
import { Pill } from "@/components/ui";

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
  const { columns, other } = groupForBoard(orders);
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
    <section aria-label={t("board.label")} className="-mx-3 overflow-x-auto px-3 pb-2 sm:-mx-4 sm:px-4 lg:-mx-6 lg:px-6">
      <div className="grid snap-x snap-mandatory auto-cols-[min(86vw,20rem)] grid-flow-col gap-4 lg:auto-cols-[minmax(16.5rem,1fr)]">
        {BOARD_COLUMNS.map((column) => {
          const list = column === "preparing" ? [...columns.preparing, ...other] : columns[column];
          const headingId = `lane-${column}`;
          return (
            <section key={column} aria-labelledby={headingId} className="flex min-w-0 snap-start flex-col">
              <header className="flex items-baseline gap-2 px-0.5 pb-2">
                <h2 id={headingId} className="text-[0.9375rem] font-semibold text-ink">
                  {title[column]}
                </h2>
                <span
                  className={`tl-display text-[0.9375rem] font-semibold ${column === "new" && list.length > 0 ? "text-brand-text" : "text-ink-subtle"}`}
                >
                  {list.length}
                </span>
              </header>
              {/* The rail the tickets hang from. */}
              <div aria-hidden="true" className={`h-1 rounded-full ${column === "new" && list.length > 0 ? "bg-brand" : "bg-ink/80"}`} />
              <ul className="flex-1 space-y-3 pt-3">
                {list.length === 0 && (
                  <li className="rounded-ticket border border-dashed border-line-strong px-3 py-6 text-center text-sm text-ink-subtle">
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

  return (
    <article
      aria-label={t("pass.ticketLabel", { reference: order.reference })}
      className={`tl-ticket border-x border-b px-3.5 pb-3.5 pt-4 ${column === "new" ? "border-brand/70" : "border-line"}`}
    >
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0">
          <Link
            href={`/orders/${order.id}`}
            aria-label={t("board.openOrder", { reference: order.reference })}
            className="tl-display block whitespace-nowrap text-[1.375rem] font-semibold leading-tight text-ink hover:underline"
          >
            {order.reference}
          </Link>
          <p className="mt-0.5 truncate text-sm text-ink-muted" title={shortTime(order.placed_at, locale)}>
            {order.customer_name ?? t("pass.noName")}
          </p>
        </div>
        <TicketTimer since={clockStart(column, order)} lane={column} prepMinutes={prepMinutes} renderedAt={renderedAt} caption={caption} />
      </div>

      {/* Cooking: when it should be ready, by the kitchen's own estimate. */}
      {column === "preparing" && order.estimated_ready_at && (
        <ReadyBy at={order.estimated_ready_at} label={shortTime(order.estimated_ready_at, locale)} renderedAt={renderedAt} />
      )}

      {(pickup || order.branch || column === "ready" || column === "out") && (
        <div className="mt-2 flex flex-wrap gap-1.5">
          {pickup && <Pill tone="brand">{t("pass.pickup")}</Pill>}
          {/* Ready and With driver hold more than one stage (driver assigned, on the way): say which. */}
          {(column === "ready" || column === "out") && <Pill tone={column === "ready" ? "good" : "info"}>{order.status_label}</Pill>}
          {order.branch && <Pill>{order.branch.name}</Pill>}
        </div>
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

      {order.driver?.display_name && (
        <p className="mt-1 text-sm text-ink-muted">
          {order.driver.pickup_eta_at && column !== "out"
            ? t("pass.driverArrives", { name: order.driver.display_name, time: shortTime(order.driver.pickup_eta_at, locale) })
            : t("pass.driver", { name: order.driver.display_name })}
          {order.driver.stage_label ? <span className="block text-ink-subtle">{order.driver.stage_label}</span> : null}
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
