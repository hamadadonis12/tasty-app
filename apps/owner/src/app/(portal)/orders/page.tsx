import Link from "next/link";

import { ApiError, api, apiPage, money, shortDateTime, shortTime } from "@/lib/api";
import { Empty, ErrorPanel, PageHeader, Pill } from "@/components/ui";
import { SetCrumbs } from "@/components/app-shell";
import { OrderBoard } from "@/components/order-board";
import { AutoPrintTickets, AutoPrintToggle } from "@/components/print-ticket";
import { ownedRestaurants, selectedBranch } from "@/lib/session";
import { groupForBoard } from "@/lib/order-board";
import type { Hours, OrderDetail, OrderLine, OrderSummary } from "@/lib/types";
import { ORDER_TABS, orderFilter } from "@/lib/order-tabs";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

const TABS = ORDER_TABS;

/**
 * Tickets that show their dishes: the New and Cooking lanes, where the cook
 * reads them. Each one's dishes come from the order's own answer (the same as
 * its page and its printed ticket); a ticket whose dishes could not be read
 * shows the item count, as before.
 */
const TICKETS_WITH_DISHES = 16;

export default async function OrdersPage({
  searchParams,
}: {
  searchParams: Promise<{ status?: string; page?: string }>;
}) {
  const { status = "live", page: pageParam } = await searchParams;
  const page = Math.max(1, Number.parseInt(pageParam ?? "1", 10) || 1);
  const t = await getT();
  const locale = await getLocale();
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);

  let orders: OrderSummary[];
  let total: number | null = null;
  let perPage = 25;
  let laterCount: number | null = null;

  try {
    /*
     * "Live" is everything not yet finished; the server filters it, and every
     * tab pages (audit OP-07) - a branch's 26th order used to be invisible.
     */
    const filter = orderFilter(status);
    const [result, later] = await Promise.all([
      apiPage<OrderSummary>(`/owner/branches/${branch.id}/orders?${filter}&page=${page}&per_page=25`),
      // How many are waiting for later, shown on the tab (agreed design).
      apiPage<OrderSummary>(`/owner/branches/${branch.id}/orders?${orderFilter("scheduled")}&page=1&per_page=1`).catch(() => null),
    ]);
    laterCount = later?.total ?? null;
    orders = result.items;
    total = result.total;
    perPage = result.perPage;
  } catch (error) {
    return (
      <ErrorPanel
        title={t("orders.loadFailed")}
        detail={error instanceof ApiError ? error.message : t("common.unknownError")}
      />
    );
  }

  const live = status === "live";
  const oneBranch = !(branch.isAll || branch.id === "");
  let lines: Record<string, OrderLine[]> = {};
  let prepMinutes = 15;

  if (live && orders.length > 0) {
    const { columns } = groupForBoard(orders);
    const cooking = [...columns.new, ...columns.preparing].slice(0, TICKETS_WITH_DISHES);
    const [details, hours] = await Promise.all([
      Promise.all(cooking.map((o) => api<OrderDetail>(`/owner/orders/${o.id}`).catch(() => null))),
      oneBranch ? api<Hours>(`/owner/branches/${branch.id}/hours`).catch(() => null) : Promise.resolve(null),
    ]);
    lines = Object.fromEntries(details.filter((d): d is OrderDetail => d !== null && Array.isArray(d.items)).map((d) => [d.id, d.items]));
    prepMinutes = hours?.preparation_minutes ?? prepMinutes;
  }

  return (
    <>
      {live && <SetCrumbs crumbs={[{ label: t("orders.boardTitle") }]} />}
      <PageHeader
        title={live ? t("orders.boardTitle") : t("nav.orders")}
        detail={live ? t("orders.boardDetail", { count: orders.length, minutes: prepMinutes, branch: branch.name }) : branch.name}
        actions={
          <>
            <nav aria-label={t("orders.tabs")} className="tl-seg max-w-full overflow-x-auto">
              {TABS.map((tab) => (
                <Link key={tab} href={`/orders?status=${tab}`} aria-current={status === tab ? "page" : undefined}>
                  {t(`orders.tab.${tab}`)}
                  {tab === "scheduled" && laterCount ? ` · ${laterCount}` : ""}
                </Link>
              ))}
            </nav>
            {live && <AutoPrintToggle branchId={oneBranch ? branch.id : null} compact />}
          </>
        }
      />

      {live && (
        // Kitchen tickets for orders accepted from now on, when switched on.
        // One branch's printer: never under "All branches" (review of PR #51).
        <AutoPrintTickets
          branchId={oneBranch ? branch.id : null}
          orders={orders.map((o) => ({ id: o.id, status: o.status, accepted_at: o.accepted_at ?? null }))}
        />
      )}

      {live && orders.length > 0 ? (
        // The pass (New / Cooking / Ready / With driver), with each order's own buttons on its ticket.
        <OrderBoard orders={orders} locale={locale} lines={lines} prepMinutes={prepMinutes} />
      ) : orders.length === 0 ? (
        <Empty
          title={t(
            status === "delivered" || status === "cancelled" || status === "scheduled" ? `orders.empty.${status}` : "orders.empty.live",
          )}
          detail={live ? t("orders.empty.liveDetail") : undefined}
        />
      ) : (
        <div className="tl-table-wrap">
          <table className="tl-table">
            <thead>
              <tr>
                <th scope="col">{t("orders.col.order")}</th>
                <th scope="col">{t("orders.col.customer")}</th>
                <th scope="col">{status === "scheduled" ? t("orders.col.for") : t("orders.col.placed")}</th>
                <th scope="col" className="num">{t("orders.col.items")}</th>
                <th scope="col" className="num">{t("orders.col.total")}</th>
                <th scope="col">{t("orders.col.status")}</th>
              </tr>
            </thead>
            <tbody>
              {orders.map((order) => (
                <tr key={order.id}>
                  <td>
                    <Link href={`/orders/${order.id}`} className="tl-display font-semibold text-ink underline-offset-2 hover:underline">
                      {order.reference}
                    </Link>
                    {order.branch && <span className="block text-[0.8125rem] text-ink-subtle">{order.branch.name}</span>}
                  </td>
                  {/* The customer's name, and the day as well as the time: these lists span days (staging report, R12). */}
                  <td className="max-w-[14rem] truncate">{order.customer_name ?? "—"}</td>
                  <td className="whitespace-nowrap">
                    {order.scheduled_for && order.status === "scheduled" ? (
                      <>
                        {t("orders.scheduledFor", { time: shortDateTime(order.scheduled_for, locale) })}
                        {order.releases_at && (
                          <span className="block text-[0.8125rem] text-ink-subtle">
                            {t("orders.kitchenAtLine", { time: shortTime(order.releases_at, locale) })}
                          </span>
                        )}
                      </>
                    ) : (
                      shortDateTime(order.placed_at, locale)
                    )}
                  </td>
                  <td className="num">{order.item_count}</td>
                  <td className="num">{money(order.total_centimes, order.currency)}</td>
                  <td>
                    <Pill tone={order.status === "delivered" ? "good" : order.status === "cancelled" ? "bad" : "info"}>{order.status_label}</Pill>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}


      {(page > 1 || (total !== null && page * perPage < total)) && (
        <nav className="flex items-center justify-between text-sm" aria-label={t("orders.pages")}>
          {page > 1 ? (
            <Link href={`/orders?status=${status}&page=${page - 1}`} className="inline-flex min-h-10 items-center rounded-control border border-line-strong bg-surface px-3 font-medium hover:bg-muted">
              {t("orders.newer")}
            </Link>
          ) : (
            <span />
          )}
          <span className="text-ink-muted">{t("orders.pageOf", { page, pages: total === null ? page : Math.max(1, Math.ceil(total / perPage)) })}</span>
          {total !== null && page * perPage < total ? (
            <Link href={`/orders?status=${status}&page=${page + 1}`} className="inline-flex min-h-10 items-center rounded-control border border-line-strong bg-surface px-3 font-medium hover:bg-muted">
              {t("orders.older")}
            </Link>
          ) : (
            <span />
          )}
        </nav>
      )}
    </>
  );
}
