import Link from "next/link";

import { ApiError, api, money, shortTime } from "@/lib/api";
import { Card, Empty, ErrorPanel, Pill } from "@/components/ui";
import { ownedRestaurants, selectedBranch } from "@/lib/session";
import type { OrderSummary } from "@/lib/types";

export const dynamic = "force-dynamic";

const TABS = [
  { key: "live", label: "Live" },
  { key: "delivered", label: "Delivered" },
  { key: "cancelled", label: "Cancelled" },
];

export default async function OrdersPage({
  searchParams,
}: {
  searchParams: Promise<{ status?: string }>;
}) {
  const { status = "live" } = await searchParams;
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
        title="Could not load orders"
        detail={error instanceof ApiError ? error.message : "Unknown error."}
      />
    );
  }

  return (
    <>
      <h1 className="text-xl font-semibold">Orders · {branch.name}</h1>

      <nav className="flex gap-2">
        {TABS.map((tab) => (
          <Link
            key={tab.key}
            href={`/orders?status=${tab.key}`}
            aria-current={status === tab.key ? "page" : undefined}
            className={`min-h-11 rounded-xl px-3 py-2 text-sm font-medium ${
              status === tab.key ? "bg-ink text-white" : "border border-black/15 bg-white"
            }`}
          >
            {tab.label}
          </Link>
        ))}
      </nav>

      <Card>
        {orders.length === 0 ? (
          <Empty title={`No ${status} orders`} />
        ) : (
          <ul className="divide-y divide-black/10">
            {orders.map((order) => (
              <li key={order.id} className="py-3">
                <Link href={`/orders/${order.id}`} className="flex items-center gap-3">
                  <div className="min-w-0 flex-1">
                    <p className="font-medium underline">{order.reference}</p>
                    <p className="truncate text-sm text-black/60">
                      {shortTime(order.placed_at)} · {order.item_count} item
                      {order.item_count === 1 ? "" : "s"} · {money(order.total_centimes)}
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
