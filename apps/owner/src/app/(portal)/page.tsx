import Link from "next/link";

import { ApiError, api, money } from "@/lib/api";
import { DailyBars } from "@/components/charts";
import { BUTTON, Card, Dot, Empty, ErrorPanel, PageHeader, Pill, ReadOnlyNotice } from "@/components/ui";
import { dayLabel } from "@/lib/format";
import { ownedRestaurants, selectedBranch } from "@/lib/session";
import type { Dashboard, Menu, OrderSummary, Report } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

/** How far back the sales chart looks: two weeks, so today has its day last week. */
const TREND_DAYS = 14;

/** Where an alert from the API sends the owner to fix it. */
const ALERT_LINKS: Record<string, { href: string; label: "today.fixMenu" | "today.fixPapers" | "today.fixHours" }> = {
  low_stock: { href: "/menu", label: "today.fixMenu" },
  sold_out: { href: "/menu", label: "today.fixMenu" },
  out_of_stock: { href: "/menu", label: "today.fixMenu" },
  documents: { href: "/compliance", label: "today.fixPapers" },
  documents_expiring: { href: "/compliance", label: "today.fixPapers" },
  compliance: { href: "/compliance", label: "today.fixPapers" },
  closed: { href: "/hours", label: "today.fixHours" },
};

/**
 * Today (portal design 2026): what needs the owner now first - orders
 * waiting, dishes running out, papers - then today's sales against the same
 * day last week, then the best sellers with their photos.
 */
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
  const lastWeek = new Date(to.getTime() - 7 * 86_400_000);
  const iso = (d: Date) => new Intl.DateTimeFormat("en-CA", { timeZone: "Africa/Kinshasa" }).format(d);

  let dashboard: Dashboard;
  let orders: OrderSummary[];
  let report: Report | null;
  let menu: Menu | null;

  try {
    [dashboard, orders, report, menu] = await Promise.all([
      api<Dashboard>(`/owner/branches/${branch.id}/dashboard`),
      api<OrderSummary[]>(`/owner/branches/${branch.id}/orders`),
      // The charts are context, not the job: if the report fails the kitchen
      // still gets its live orders.
      api<Report>(`/owner/branches/${branch.id}/reports?from=${iso(from)}&to=${iso(to)}`).catch(() => null),
      // Only for the best sellers' photos; one branch's menu.
      branch.isAll ? Promise.resolve(null) : api<Menu>(`/owner/branches/${branch.id}/menu`).catch(() => null),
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
  const live = (orders ?? []).filter((order) => order.status !== "delivered" && order.status !== "cancelled");
  const waiting = live.filter((o) => o.status === "placed").length;
  const alerts = dashboard.alerts ?? [];

  const daily = report?.daily ?? [];
  const todayIso = iso(to);
  const lastWeekIso = iso(lastWeek);
  const lastWeekRevenue = daily.find((d) => d.date === lastWeekIso)?.revenue_centimes ?? null;
  const todayRevenue = dashboard.revenue_today_centimes;
  const weekday = new Intl.DateTimeFormat(locale === "fr" ? "fr-FR" : "en-GB", { weekday: "long", timeZone: "Africa/Kinshasa" }).format(lastWeek);
  const dateLine = new Intl.DateTimeFormat(locale === "fr" ? "fr-FR" : "en-GB", { weekday: "long", day: "numeric", month: "long", timeZone: "Africa/Kinshasa" }).format(to);

  const photos = new Map<string, string>();
  for (const category of menu?.categories ?? []) {
    for (const item of category.items) if (item.image_url) photos.set(item.name.toLowerCase(), item.image_url);
  }
  const best = (report?.top_items ?? []).slice(0, 5);
  const bestMax = Math.max(1, ...best.map((b) => b.quantity));

  return (
    <>
      <PageHeader
        title={t("today.title")}
        detail={`${branch.name}, ${dateLine}`}
        actions={dashboard.read_only ? <Pill tone="warn">{t("common.readOnly")}</Pill> : undefined}
      />

      {dashboard.read_only && <ReadOnlyNotice text={t("common.readOnlyNotice")} />}

      <div className="grid items-start gap-6 xl:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
        <div className="space-y-6">
          {/* What needs a person now, most urgent first. */}
          <section aria-labelledby="needs-you" className="rounded-panel border border-line bg-surface">
            <h2 id="needs-you" className="px-4 pt-4 text-[1.0625rem] font-semibold sm:px-5">
              {t("today.needsYou")}
            </h2>
            {waiting === 0 && alerts.length === 0 ? (
              <p className="flex items-center gap-2 px-4 pb-5 pt-2 text-sm text-ink-muted sm:px-5">
                <Dot tone="good" />
                {t("dashboard.allClear")}
              </p>
            ) : (
              <ul className="mt-2 divide-y divide-line border-t border-line">
                {waiting > 0 && (
                  <li className="flex flex-wrap items-center gap-3 bg-brand-soft px-4 py-3 sm:px-5">
                    <Dot tone="brand" />
                    <span className="min-w-0 flex-1 font-semibold text-ink">{t("live.waiting", { count: waiting })}</span>
                    <Link href="/orders" className={BUTTON.primary}>
                      {t("today.openOrders")}
                    </Link>
                  </li>
                )}
                {alerts.map((alert) => {
                  const fix = ALERT_LINKS[alert.type];
                  return (
                    <li key={alert.type} className="flex flex-wrap items-center gap-3 px-4 py-3 sm:px-5">
                      <Dot tone={alert.type === "low_stock" || alert.type.includes("expir") ? "warn" : alert.type.includes("sold") || alert.type.includes("out") ? "bad" : "info"} />
                      <span className="min-w-0 flex-1 text-sm text-ink">{alert.message}</span>
                      {fix && (
                        <Link href={fix.href} className={BUTTON.secondary}>
                          {t(fix.label)}
                        </Link>
                      )}
                    </li>
                  );
                })}
              </ul>
            )}
          </section>

          <Card
            title={t("dashboard.liveOrders")}
            detail={t("today.liveCount", { count: live.length })}
            flush
            action={
              <Link href="/orders" className={BUTTON.quiet}>
                {t("today.toThePass")}
              </Link>
            }
          >
            {live.length === 0 ? (
              <p className="px-4 py-5 text-sm text-ink-muted sm:px-5">{t("dashboard.nothingCookingDetail")}</p>
            ) : (
              <ul className="divide-y divide-line">
                {live.slice(0, 8).map((order) => (
                  <li key={order.id}>
                    <Link href={`/orders/${order.id}`} className="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 gap-y-1 px-4 py-3 hover:bg-muted sm:grid-cols-[7rem_minmax(0,1fr)_auto_auto] sm:px-5">
                      <span className="tl-display font-semibold text-ink">{order.reference}</span>
                      <span className="col-span-2 row-start-2 min-w-0 text-sm text-ink-muted sm:col-span-1 sm:row-start-auto">
                        {/* Labelled, customer first (staging report, item 16): a bare
                            name here was the driver's, read as the customer's. */}
                        {order.customer_name && <span className="block truncate">{t("dashboard.customerName", { name: order.customer_name })}</span>}
                        {order.driver?.display_name && <span className="block truncate">{t("dashboard.driverName", { name: order.driver.display_name })}</span>}
                      </span>
                      <span className="justify-self-end sm:justify-self-start">
                        <Pill tone={order.status === "placed" ? "brand" : order.status === "ready" ? "good" : "info"}>{order.status_label}</Pill>
                      </span>
                      <span className="tl-num hidden text-right text-sm text-ink sm:block">{money(order.total_centimes, order.currency)}</span>
                    </Link>
                  </li>
                ))}
              </ul>
            )}
          </Card>
        </div>

        <div className="space-y-6">
          {todayRevenue !== null && (
            <Card title={t("today.sales")}>
              <p className="tl-display text-[2rem] font-semibold leading-tight text-ink">{money(todayRevenue)}</p>
              <p className="mt-1 text-sm text-ink-muted">
                {t("today.deliveredCancelled", { delivered: dashboard.delivered_today, cancelled: dashboard.cancelled_today })}
              </p>
              {/* Other currencies beside the francs, never added in (NF-127). */}
              {otherCurrencies(dashboard.revenue_today_by_currency).map((line) => (
                <p key={line} className="tl-num mt-0.5 text-sm text-ink-muted">{line}</p>
              ))}

              {lastWeekRevenue !== null && (
                <dl className="mt-5 space-y-3">
                  <Compare label={t("today.soFar")} value={todayRevenue} max={Math.max(todayRevenue, lastWeekRevenue)} strong />
                  <Compare label={t("today.lastWeekDay", { weekday })} value={lastWeekRevenue} max={Math.max(todayRevenue, lastWeekRevenue)} />
                </dl>
              )}

              {daily.length > 0 && (
                <div className="mt-6 border-t border-line pt-4">
                  <p className="mb-2 text-sm font-medium text-ink">{t("dashboard.revenueTrend", { days: TREND_DAYS })}</p>
                  <DailyBars
                    points={daily.map((d) => ({ date: d.date, value: d.revenue_centimes }))}
                    format={(v) => money(v)}
                    formatDate={(d) => dayLabel(d, locale)}
                    todayLabel={t("dashboard.today")}
                    emptyLabel={t("dashboard.noSalesYet")}
                    highlight={todayIso}
                  />
                </div>
              )}
            </Card>
          )}

          <Card title={t("dashboard.topDishes")} detail={t("today.bestDetail", { days: TREND_DAYS })} flush>
            {best.length === 0 ? (
              <p className="px-4 py-5 text-sm text-ink-muted sm:px-5">{t("dashboard.noSalesYet")}</p>
            ) : (
              <ol className="divide-y divide-line">
                {best.map((item, index) => {
                  const photo = photos.get(item.name.toLowerCase());
                  return (
                    <li key={item.name} className="flex items-center gap-3 px-4 py-2.5 sm:px-5">
                      <span className="tl-num w-4 text-sm text-ink-subtle">{index + 1}</span>
                      {photo ? (
                        // eslint-disable-next-line @next/next/no-img-element -- served from the storage disk, any host
                        <img src={photo} alt="" className="h-11 w-11 shrink-0 rounded-control border border-line object-cover" />
                      ) : (
                        <span aria-hidden="true" className="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-control border border-line bg-muted font-display font-semibold text-ink-subtle">
                          {item.name.charAt(0).toUpperCase()}
                        </span>
                      )}
                      <span className="min-w-0 flex-1">
                        <span className="block truncate font-medium text-ink">{item.name}</span>
                        <span aria-hidden="true" className="mt-1 block h-1.5 rounded-full bg-muted">
                          <span className="block h-1.5 rounded-full bg-brand" style={{ width: `${Math.max(4, (item.quantity / bestMax) * 100)}%` }} />
                        </span>
                      </span>
                      <span className="tl-num shrink-0 text-sm text-ink-muted">{t("dashboard.soldCount", { count: item.quantity })}</span>
                    </li>
                  );
                })}
              </ol>
            )}
          </Card>
        </div>
      </div>
    </>
  );
}

/** One line of today against the same day last week: name, figure, and a bar to the larger of the two. */
function Compare({ label, value, max, strong = false }: { label: string; value: number; max: number; strong?: boolean }) {
  return (
    <div>
      <div className="flex items-baseline justify-between gap-3 text-sm">
        <dt className={strong ? "font-medium text-ink" : "text-ink-muted"}>{label}</dt>
        <dd className={`tl-num ${strong ? "font-semibold text-ink" : "text-ink-muted"}`}>{money(value)}</dd>
      </div>
      <div aria-hidden="true" className="mt-1.5 h-2 rounded-full bg-muted">
        <div className={`h-2 rounded-full ${strong ? "bg-brand" : "bg-line-strong"}`} style={{ width: `${max > 0 ? Math.max(2, (value / max) * 100) : 0}%` }} />
      </div>
    </div>
  );
}

/** "+ $25.00" for takings in currencies other than francs, one per line. */
function otherCurrencies(byCurrency: Record<string, number> | null | undefined): string[] {
  return Object.entries(byCurrency ?? {})
    .filter(([currency, amount]) => currency !== "CDF" && amount > 0)
    .map(([currency, amount]) => `+ ${money(amount, currency)}`);
}
