import Link from "next/link";

import { ApiError, api, money } from "@/lib/api";
import { DailyBars, RankedBars } from "@/components/charts";
import { Card, Empty, ErrorPanel, Pill, ReadOnlyNotice } from "@/components/ui";
import { dayLabel } from "@/lib/format";
import { ownedRestaurants, selectedBranch } from "@/lib/session";
import type { Dashboard, OrderSummary, Report } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

/** How far back the dashboard's charts look. */
const TREND_DAYS = 14;

/** What is happening in this kitchen right now, and how the last two weeks went. */
export default async function DashboardPage() {
  const t = await getT();
  const locale = await getLocale();
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);

  if (branch.id === "") {
    return <Empty title={t("dashboard.noBranches")} detail={t("dashboard.noBranchesDetail")} />;
  }

  /*
   * Dates in Kinshasa time, like the API's "today" (audit OP-16). From
   * midnight to 1 am the UTC date was still yesterday, so the chart left
   * today out.
   */
  const to = new Date();
  const from = new Date(to.getTime() - (TREND_DAYS - 1) * 86_400_000);
  const iso = (d: Date) => new Intl.DateTimeFormat("en-CA", { timeZone: "Africa/Kinshasa" }).format(d);

  let dashboard: Dashboard;
  let orders: OrderSummary[];
  let report: Report | null;

  try {
    [dashboard, orders, report] = await Promise.all([
      api<Dashboard>(`/owner/branches/${branch.id}/dashboard`),
      api<OrderSummary[]>(`/owner/branches/${branch.id}/orders`),
      // The charts are context, not the job: if the report fails the kitchen
      // still gets its live orders.
      api<Report>(`/owner/branches/${branch.id}/reports?from=${iso(from)}&to=${iso(to)}`).catch(() => null),
    ]);
  } catch (error) {
    return (
      <ErrorPanel
        title={t("dashboard.loadFailed")}
        // The plain message only; codes and field names stay in the logs
        // (audit NF-132).
        detail={error instanceof ApiError ? error.message : t("common.unknownError")}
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

  const daily = report?.daily ?? [];
  const waiting = live.filter((o) => o.status === "placed").length;

  return (
    <>
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <p className="text-sm text-black/65">{t("dashboard.overview")}</p>
          <h1 className="text-2xl font-semibold tracking-tight">{branch.name}</h1>
        </div>
        {dashboard.read_only && <Pill tone="warn">{t("common.readOnly")}</Pill>}
      </div>

      {dashboard.read_only && <ReadOnlyNotice text={t("common.readOnlyNotice")} />}

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <Kpi
          label={t("dashboard.liveOrders")}
          value={String(dashboard.live_orders)}
          hint={waiting > 0 ? t("dashboard.waitingToAccept", { count: waiting }) : t("dashboard.allAccepted")}
          tone={waiting > 0 ? "attention" : "calm"}
        />
        <Kpi
          label={t("dashboard.deliveredToday")}
          value={String(dashboard.delivered_today)}
          hint={t("dashboard.cancelledCount", { count: dashboard.cancelled_today })}
        />
        {dashboard.revenue_today_centimes !== null && (
          <Kpi
            label={t("dashboard.revenueToday")}
            value={money(dashboard.revenue_today_centimes)}
            // Other currencies beside the francs, never added in (NF-127).
            hint={otherCurrencies(dashboard.revenue_today_by_currency)}
          />
        )}
        <Kpi
          label={t("dashboard.averageOrder")}
          value={report ? money(report.average_order_centimes) : "—"}
          hint={report ? t("dashboard.deliveredInPeriod", { count: report.orders_delivered, days: TREND_DAYS }) : undefined}
        />
      </div>

      <div className="grid gap-4 lg:grid-cols-3">
        <div className="lg:col-span-2">
          <Card
            title={t("dashboard.revenueTrend", { days: TREND_DAYS })}
            action={
              report ? (
                <span className="text-sm font-semibold tabular-nums">{money(report.revenue_centimes)}</span>
              ) : undefined
            }
          >
            <DailyBars
              points={daily.map((d) => ({ date: d.date, value: d.revenue_centimes }))}
              format={(v) => money(v)}
              formatDate={(d) => dayLabel(d, locale)}
              todayLabel={t("dashboard.today")}
              emptyLabel={t("dashboard.noSalesYet")}
            />
          </Card>
        </div>

        <Card title={t("dashboard.topDishes")}>
          <RankedBars
            rows={(report?.top_items ?? []).map((item) => ({
              label: item.name,
              value: item.quantity,
              detail: t("dashboard.soldCount", { count: item.quantity }),
            }))}
            emptyLabel={t("dashboard.noSalesYet")}
          />
        </Card>
      </div>

      <div className="grid gap-4 lg:grid-cols-3">
        <div className="lg:col-span-2">
          <Card
            title={t("dashboard.liveOrders")}
            action={
              <Link href="/orders" className="text-sm font-medium underline">
                {t("dashboard.allOrders")}
              </Link>
            }
          >
            {live.length === 0 ? (
              <Empty title={t("dashboard.nothingCooking")} detail={t("dashboard.nothingCookingDetail")} />
            ) : (
              <ul className="divide-y divide-black/10">
                {live.slice(0, 8).map((order) => (
                  <li key={order.id} className="flex items-center gap-3 py-3">
                    <div className="min-w-0 flex-1">
                      <Link href={`/orders/${order.id}`} className="font-medium underline">
                        {order.reference}
                      </Link>
                      <p className="truncate text-sm text-black/60">
                        {t("common.items", { count: order.item_count })} ·{" "}
                        {money(order.total_centimes, order.currency)}
                        {/* Labelled, customer first (staging report, item 16): a bare
                            name here was the driver's, read as the customer's. */}
                        {order.customer_name ? ` · ${t("dashboard.customerName", { name: order.customer_name })}` : ""}
                        {order.driver?.display_name ? ` · ${t("dashboard.driverName", { name: order.driver.display_name })}` : ""}
                      </p>
                    </div>
                    <Pill tone={order.status === "placed" ? "bad" : order.status === "ready" ? "warn" : "info"}>
                      {order.status_label}
                    </Pill>
                  </li>
                ))}
              </ul>
            )}
          </Card>
        </div>

        <Card title={t("dashboard.needsAttention")}>
          {dashboard.alerts.length === 0 ? (
            <p className="text-sm text-black/65">{t("dashboard.allClear")}</p>
          ) : (
            <ul className="space-y-2">
              {dashboard.alerts.map((alert) => (
                <li key={alert.type} className="flex items-start gap-2 text-sm">
                  <Pill tone={alert.type === "low_stock" ? "warn" : "info"}>{alert.count}</Pill>
                  <span>{alert.message}</span>
                </li>
              ))}
            </ul>
          )}
        </Card>
      </div>
    </>
  );
}

/** "+ $25.00" for takings in currencies other than francs, or nothing. */
function otherCurrencies(byCurrency: Record<string, number> | null | undefined): string | undefined {
  const parts = Object.entries(byCurrency ?? {})
    .filter(([currency, amount]) => currency !== "CDF" && amount > 0)
    .map(([currency, amount]) => `+ ${money(amount, currency)}`);
  return parts.length > 0 ? parts.join(" · ") : undefined;
}

/** A headline number. "attention" draws the eye when the kitchen has work waiting. */
function Kpi({
  label,
  value,
  hint,
  tone = "calm",
}: {
  label: string;
  value: string;
  hint?: string;
  tone?: "calm" | "attention";
}) {
  return (
    <div
      className={`rounded-2xl border p-4 ${
        tone === "attention" ? "border-brand/50 bg-brand/10" : "border-black/10 bg-white"
      }`}
    >
      <p className="text-xs font-medium uppercase tracking-wide text-black/65">{label}</p>
      <p className="mt-1 text-2xl font-semibold tabular-nums sm:text-3xl">{value}</p>
      {hint && <p className="mt-1 text-xs text-black/60">{hint}</p>}
    </div>
  );
}
