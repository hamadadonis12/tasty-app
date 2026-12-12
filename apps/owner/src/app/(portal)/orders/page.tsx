import Link from "next/link";

import { ApiError, apiPage, money, shortDateTime, shortTime } from "@/lib/api";
import { Card, Empty, ErrorPanel, Pill } from "@/components/ui";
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
      <h1 className="text-xl font-semibold">{t("orders.title", { branch: branch.name })}</h1>

      <nav className="flex gap-2">
        {TABS.map((tab) => (
          <Link
            key={tab}
            href={`/orders?status=${tab}`}
            aria-current={status === tab ? "page" : undefined}
            className={`min-h-11 rounded-xl px-3 py-2 text-sm font-medium ${
              status === tab ? "bg-primary text-on-primary" : "border border-black/15 bg-white"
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
                    <p className="truncate text-sm text-black/60">
                      {shortTime(order.placed_at, locale)} ·{" "}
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

      {(page > 1 || (total !== null && page * perPage < total)) && (
        <nav className="flex items-center justify-between text-sm" aria-label={t("orders.pages")}>
          {page > 1 ? (
            <Link href={`/orders?status=${status}&page=${page - 1}`} className="min-h-11 rounded-xl border border-black/15 bg-white px-3 py-2">
              {t("orders.newer")}
            </Link>
          ) : (
            <span />
          )}
          <span className="text-black/60">{t("orders.pageOf", { page, pages: total === null ? page : Math.max(1, Math.ceil(total / perPage)) })}</span>
          {total !== null && page * perPage < total ? (
            <Link href={`/orders?status=${status}&page=${page + 1}`} className="min-h-11 rounded-xl border border-black/15 bg-white px-3 py-2">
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
