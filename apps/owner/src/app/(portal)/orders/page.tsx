import Link from "next/link";

import { ApiError, apiPage, money, shortDateTime, shortTime } from "@/lib/api";
import { Card, Empty, ErrorPanel, Pill } from "@/components/ui";
import { OrderBoard } from "@/components/order-board";
import { AutoPrintTickets, AutoPrintToggle } from "@/components/print-ticket";
import { ownedRestaurants, selectedBranch } from "@/lib/session";
import type { OrderSummary } from "@/lib/types";
import { ORDER_TABS, orderFilter } from "@/lib/order-tabs";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

const TABS = ORDER_TABS;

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

  try {
    /*
     * "Live" is everything not yet finished; the server filters it, and every
     * tab pages (audit OP-07) - a branch's 26th order used to be invisible.
     */
    const filter = orderFilter(status);
    const result = await apiPage<OrderSummary>(`/owner/branches/${branch.id}/orders?${filter}&page=${page}&per_page=25`);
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

  return (
    <>
      <h1 className="text-2xl font-semibold tracking-tight">{t("orders.title", { branch: branch.name })}</h1>

      <nav className="inline-flex max-w-full gap-1 overflow-x-auto rounded-xl border border-line bg-surface p-1 shadow-sm">
        {TABS.map((tab) => (
          <Link
            key={tab}
            href={`/orders?status=${tab}`}
            aria-current={status === tab ? "page" : undefined}
            className={`inline-flex min-h-10 items-center whitespace-nowrap rounded-lg px-4 text-sm font-medium ${
              status === tab ? "bg-brand-soft text-brand-text" : "text-black/65 hover:bg-muted hover:text-ink"
            }`}
          >
            {t(`orders.tab.${tab}`)}
          </Link>
        ))}
      </nav>

      {status === "live" && (
        <>
          {/* Kitchen tickets for orders accepted from now on, when switched on. */}
          {/* One branch's printer: never under "All branches" (review of PR #51). */}
          <AutoPrintToggle branchId={branch.isAll || branch.id === "" ? null : branch.id} />
          <AutoPrintTickets
            branchId={branch.isAll || branch.id === "" ? null : branch.id}
            orders={orders.map((o) => ({ id: o.id, status: o.status, accepted_at: o.accepted_at ?? null }))}
          />
        </>
      )}

      {status === "live" && orders.length > 0 ? (
        // The kitchen's board (New / Preparing / Ready / Out for delivery),
        // with each order's own buttons on its card.
        <OrderBoard orders={orders} locale={locale} />
      ) : (
        <Card>
          {orders.length === 0 ? (
            <Empty
              title={t(
                status === "delivered" || status === "cancelled" || status === "scheduled"
                  ? `orders.empty.${status}`
                  : "orders.empty.live",
              )}
            />
          ) : (
            <ul className="divide-y divide-black/10">
              {orders.map((order) => (
                <li key={order.id} className="py-3">
                  <Link href={`/orders/${order.id}`} className="flex items-center gap-3">
                    <div className="min-w-0 flex-1">
                      <p className="font-medium underline">{order.reference}</p>
                      {order.scheduled_for && order.status === "scheduled" && (
                        <p className="text-sm font-medium">
                          {t("orders.scheduledFor", { time: shortDateTime(order.scheduled_for, locale) })}
                          {order.releases_at
                            ? ` · ${t("orders.kitchenAt", { time: shortTime(order.releases_at, locale) })}`
                            : ""}
                        </p>
                      )}
                      {/* The customer's name, and the day as well as the time:
                          these lists span days (staging report, R12). */}
                      {order.customer_name && <p className="truncate text-sm">{order.customer_name}</p>}
                      <p className="truncate text-sm text-black/60">
                        {t("orders.placedAt", { time: shortDateTime(order.placed_at, locale) })} ·{" "}
                        {t("common.items", { count: order.item_count })} ·{" "}
                        {money(order.total_centimes, order.currency)}
                        {order.branch ? ` · ${order.branch.name}` : ""}
                      </p>
                    </div>
                    <Pill
                      tone={
                        order.status === "delivered"
                          ? "good"
                          : order.status === "cancelled"
                            ? "bad"
                            : "info"
                      }
                    >
                      {order.status_label}
                    </Pill>
                  </Link>
                </li>
              ))}
            </ul>
          )}
        </Card>
      )}

      {(page > 1 || (total !== null && page * perPage < total)) && (
        <nav className="flex items-center justify-between text-sm" aria-label={t("orders.pages")}>
          {page > 1 ? (
            <Link href={`/orders?status=${status}&page=${page - 1}`} className="inline-flex min-h-11 items-center rounded-lg border border-line bg-surface px-3 font-medium hover:bg-muted">
              {t("orders.newer")}
            </Link>
          ) : (
            <span />
          )}
          <span className="text-black/60">{t("orders.pageOf", { page, pages: total === null ? page : Math.max(1, Math.ceil(total / perPage)) })}</span>
          {total !== null && page * perPage < total ? (
            <Link href={`/orders?status=${status}&page=${page + 1}`} className="inline-flex min-h-11 items-center rounded-lg border border-line bg-surface px-3 font-medium hover:bg-muted">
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
