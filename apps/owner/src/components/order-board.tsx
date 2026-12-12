import Link from "next/link";

import { ago, money, shortTime } from "@/lib/format";
import { BOARD_COLUMNS, groupForBoard, type BoardColumn } from "@/lib/order-board";
import type { Locale } from "@/lib/i18n/translate";
import { getT } from "@/lib/i18n/server";
import type { OrderSummary } from "@/lib/types";
import { StageActions } from "@/components/stage-actions";
import { Pill } from "@/components/ui";

/* Each column's colour mark: only the New column is orange - that is the one that needs a person now. */
const ACCENT: Record<BoardColumn, string> = {
  new: "bg-brand",
  preparing: "bg-sky-500",
  ready: "bg-emerald-500",
  out: "bg-violet-500",
};

/**
 * The live orders as a kitchen board: New, Preparing, Ready, Out for
 * delivery. Each card has the same buttons as the order's own page (the
 * stages come from the API), so a tablet on the pass can work the whole
 * service from here. The chime and the "waiting" banner are in the shell and
 * unchanged.
 *
 * Four columns side by side from 1024 px (a landscape kitchen tablet), two on
 * a portrait tablet, one under the other on a phone.
 */
export async function OrderBoard({ orders, locale }: { orders: OrderSummary[]; locale: Locale }) {
  const t = await getT();
  const { columns, other } = groupForBoard(orders);
  const title: Record<BoardColumn, string> = {
    new: t("board.new"),
    preparing: t("board.preparing"),
    ready: t("board.ready"),
    out: t("board.out"),
  };

  return (
    <section aria-label={t("board.label")} className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
      {BOARD_COLUMNS.map((column) => {
        const list = column === "preparing" ? [...columns.preparing, ...other] : columns[column];
        return (
          <div key={column} className="flex min-w-0 flex-col rounded-2xl border border-line bg-muted/60">
            <h2 className="flex items-center gap-2 px-4 py-3 text-sm font-semibold text-ink">
              <span aria-hidden="true" className={`h-2.5 w-2.5 rounded-full ${ACCENT[column]}`} />
              {title[column]}
              <span className="ml-auto rounded-full bg-surface px-2 py-0.5 text-xs font-semibold tabular-nums text-black/70 ring-1 ring-line">
                {list.length}
              </span>
            </h2>
            <ul className="flex-1 space-y-3 px-3 pb-3">
              {list.length === 0 && (
                <li className="rounded-xl border border-dashed border-line-strong px-3 py-6 text-center text-sm text-black/50">
                  {t("board.emptyColumn")}
                </li>
              )}
              {list.map((order) => (
                <li
                  key={order.id}
                  className={`rounded-xl border bg-surface p-3 shadow-sm ${
                    column === "new" ? "border-brand/60 ring-1 ring-brand/30" : "border-line"
                  }`}
                >
                  <div className="flex items-start justify-between gap-2">
                    <Link
                      href={`/orders/${order.id}`}
                      aria-label={t("board.openOrder", { reference: order.reference })}
                      className="whitespace-nowrap text-base font-semibold tabular-nums text-ink hover:underline"
                    >
                      {order.reference}
                    </Link>
                    <span className="text-right text-xs text-black/60" title={shortTime(order.placed_at, locale)}>
                      {ago(order.placed_at, locale)}
                    </span>
                  </div>
                  {order.customer_name && <p className="mt-0.5 truncate text-sm text-black/70">{order.customer_name}</p>}
                  <p className="mt-1 text-sm text-black/60">
                    {t("common.items", { count: order.item_count })} · {money(order.total_centimes, order.currency)}
                  </p>
                  <div className="mt-2 flex flex-wrap gap-1.5">
                    {/* Ready and Out hold more than one stage (e.g. driver coming): say which. */}
                    {(column === "ready" || column === "out") && <Pill tone={column === "ready" ? "good" : "info"}>{order.status_label}</Pill>}
                    {order.driver?.display_name && <Pill>{order.driver.display_name}</Pill>}
                    {order.branch && <Pill>{order.branch.name}</Pill>}
                  </div>
                  {order.available_stages.length > 0 && (
                    <div className="mt-3 border-t border-line pt-3">
                      <StageActions orderId={order.id} stages={order.available_stages} />
                    </div>
                  )}
                </li>
              ))}
            </ul>
          </div>
        );
      })}
    </section>
  );
}
