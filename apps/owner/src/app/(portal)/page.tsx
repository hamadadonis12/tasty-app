import Link from "next/link";

import { ApiError, api, money } from "@/lib/api";
import { Card, Empty, ErrorPanel, Pill, ReadOnlyNotice, Stat } from "@/components/ui";
import { ownedRestaurants, selectedBranch } from "@/lib/session";
import type { Dashboard, OrderSummary } from "@/lib/types";

export const dynamic = "force-dynamic";

/** What is happening in this kitchen right now. */
export default async function DashboardPage() {
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);

  if (branch.id === "") {
    return <Empty title="No branches yet" detail="Ask TastyLife to add one to your account." />;
  }

  let dashboard: Dashboard;
  let orders: OrderSummary[];

  try {
    [dashboard, orders] = await Promise.all([
      api<Dashboard>(`/owner/branches/${branch.id}/dashboard`),
      api<OrderSummary[]>(`/owner/branches/${branch.id}/orders`),
    ]);
  } catch (error) {
    return (
      <ErrorPanel
        title="Could not load the dashboard"
        detail={
          error instanceof ApiError
            ? `${error.message} (${error.code}${
                Object.keys(error.fieldErrors).length > 0
                  ? `: ${Object.entries(error.fieldErrors)
                      .map(([field, messages]) => `${field} — ${messages.join(", ")}`)
                      .join("; ")}`
                  : ""
              })`
            : "Unknown error."
        }
      />
    );
  }

  /*
   * "Live" is not a status the backend has - it is every order that has not
   * finished. Filtered here rather than asking for a status the API would
   * reject, which is what the first version did.
   */
  const live = orders.filter(
    (order) => order.status !== "delivered" && order.status !== "cancelled",
  );

  return (
    <>
      <div className="flex items-center justify-between gap-3">
        <h1 className="text-xl font-semibold">{branch.name}</h1>
        {dashboard.read_only && <Pill tone="warn">Read-only</Pill>}
      </div>

      {dashboard.read_only && <ReadOnlyNotice />}

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <Stat label="Live orders" value={String(dashboard.live_orders)} />
        <Stat label="Delivered today" value={String(dashboard.delivered_today)} />
        <Stat label="Cancelled today" value={String(dashboard.cancelled_today)} />
        <Stat label="Revenue today" value={money(dashboard.revenue_today_centimes)} />
      </div>

      {dashboard.alerts.length > 0 && (
        <Card title="Needs attention">
          <ul className="space-y-2">
            {dashboard.alerts.map((alert) => (
              <li key={alert.type} className="flex items-start gap-2 text-sm">
                <Pill tone={alert.type === "low_stock" ? "warn" : "info"}>{alert.count}</Pill>
                <span>{alert.message}</span>
              </li>
            ))}
          </ul>
        </Card>
      )}

      <Card
        title="Live orders"
        action={
          <Link href="/orders" className="text-sm font-medium underline">
            All orders
          </Link>
        }
      >
        {live.length === 0 ? (
          <Empty title="Nothing cooking" detail="New orders appear here as customers place them." />
        ) : (
          <ul className="divide-y divide-black/10">
            {live.slice(0, 8).map((order) => (
              <li key={order.id} className="flex items-center gap-3 py-3">
                <div className="min-w-0 flex-1">
                  <Link href={`/orders/${order.id}`} className="font-medium underline">
                    {order.reference}
                  </Link>
                  <p className="truncate text-sm text-black/60">
                    {order.item_count} item{order.item_count === 1 ? "" : "s"} ·{" "}
                    {money(order.total_centimes)}
                    {order.driver?.display_name ? ` · ${order.driver.display_name}` : ""}
                  </p>
                </div>
                <Pill tone={order.status === "ready" ? "warn" : "info"}>{order.status_label}</Pill>
              </li>
            ))}
          </ul>
        )}
      </Card>
    </>
  );
}
