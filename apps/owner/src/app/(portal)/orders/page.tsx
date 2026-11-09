import Link from "next/link";

import { ApiError, api, money, shortTime } from "@/lib/api";
import { Card, Empty, ErrorPanel, Pill } from "@/components/ui";
import { ownedRestaurants, selectedBranch } from "@/lib/session";
import type { OrderSummary } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

const TABS = ["live", "delivered", "cancelled"] as const;

export default async function OrdersPage({
  searchParams,
}: {
  searchParams: Promise<{ status?: string }>;
}) {
  const { status = "live" } = await searchParams;
  const t = await getT();
  const locale = await getLocale();
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);

  let orders: OrderSummary[];

  try {
    /*
     * "Live" is not a backend status - it is everything that has not finished.
     * Delivered and cancelled are real statuses and are filtered by the server,
     * which matters once a branch has more orders than one page.
     */
    const query = status === "live" ? "" : `?status=${encodeURIComponent(status)}`;
    const all = await api<OrderSummary[]>(`/owner/branches/${branch.id}/orders${query}`);

    orders =
      status === "live"
        ? all.filter((order) => order.status !== "delivered" && order.status !== "cancelled")
        : all;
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
              status === tab ? "bg-ink text-white" : "border border-black/15 bg-white"
            }`}
          >
            {t(`orders.tab.${tab}`)}
          </Link>
        ))}
      </nav>

      <Card>
        {orders.length === 0 ? (
          <Empty
            title={t(
              status === "delivered" || status === "cancelled"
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
    </>
  );
}
