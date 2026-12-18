import Link from "next/link";

import { DailyBars, HourlyBars, RankedBars } from "@/components/charts";
import { ActionLink, PageHeader } from "@/components/page";
import { Card, Pill, Stat, Table, Who } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, api, money, shortTime } from "@/lib/api";
import { dayLabel, waitLength } from "@/lib/format";
import type { Integrations } from "@/lib/integration-types";
import { compare, problems, type DashboardSummary, type Delta } from "@/lib/overview";
import { currentUser } from "@/lib/session";
import type { Dashboard } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";

export const dynamic = "force-dynamic";

/**
 * The operations home (admin design close-out): today's figures beside the
 * same weekday last week, orders by hour, and every problem waiting for a
 * person, each linking to the page where it is dealt with.
 *
 * Every figure is one the backend computed. If a call fails the page says
 * so, because a dashboard showing zeros looks exactly like a quiet afternoon.
 */
export default async function OverviewPage() {
  const t = await getT();
  const locale = await getLocale();
  const user = await currentUser();
  const permissions = user?.permissions ?? null;
  const can = (p: string) => permissions === null || permissions.includes(p);

  let dashboard: Dashboard;
  let summary: DashboardSummary;

  try {
    [dashboard, summary] = await Promise.all([api<Dashboard>("/admin/dashboard"), api<DashboardSummary>("/admin/dashboard/summary")]);
  } catch (error) {
    return (
      <>
        <PageHeader title={t("src_layout.overview")} />
        <LoadFailure what={t("src_page.the_overview")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />
      </>
    );
  }

  // POS failures come from the integrations page's own call, for those who may open it.
  const pos = can("admin.partner.manage")
    ? await api<Integrations>("/admin/integrations").then((i) => i.connections, () => null)
    : null;

  const currency = summary.currency;
  const today = summary.today;
  const before = summary.same_day_last_week;
  const weekday = new Intl.DateTimeFormat(locale === "fr" ? "fr-FR" : "en-GB", { weekday: "long", timeZone: summary.timezone }).format(
    new Date(summary.generated_at),
  );
  const vs = (delta: Delta | null) =>
    delta === null
      ? undefined
      : {
          text:
            delta.direction === "flat"
              ? t("home.same", { day: weekday })
              : delta.percent === null
                ? t("home.vsNone", { day: weekday })
                : t("home.vs", { percent: `${delta.percent > 0 ? "+" : ""}${delta.percent}%`, day: weekday }),
          direction: delta.direction,
          good: delta.good,
        };

  const list = problems(summary, dashboard.attention ?? null, dashboard.deliveries.stuck, pos, permissions);
  const open = list.filter((p) => p.count > 0);
  const clear = list.filter((p) => p.count === 0);
  const trend = dashboard.trend ?? [];
  const hourLabel = (h: number) => `${String(h).padStart(2, "0")}:00`;

  return (
    <>
      <PageHeader
        title={t("src_layout.overview")}
        actions={
          <>
            {can("admin.delivery.view") && <ActionLink href="/live-map">{t("home.openLiveMap")}</ActionLink>}
            {can("admin.order.view") && (
              <ActionLink href="/orders" primary>
                {t("home.openOrders")}
              </ActionLink>
            )}
          </>
        }
      />

      {/* Right now (portal design 2027): what is moving this minute, on the
          near-black panel, each figure opening the page behind it. */}
      <section aria-label={t("home.kpis")} className="space-y-3">
        <div className="rounded-2xl border border-[var(--tl-nav-line)] bg-[var(--tl-nav-bg)] px-5 py-5 text-white sm:px-6">
          <p className="flex items-center gap-2 text-[13px] text-[var(--tl-nav-text)]">
            <span aria-hidden="true" className="h-2 w-2 rounded-full bg-[#3dd68c] shadow-[0_0_0_4px_rgb(61_214_140_/_0.18)]" />
            {t("home.description", { time: shortTime(summary.generated_at, locale) })}
          </p>
          <dl className="mt-4 grid grid-cols-2 gap-5 tabular-nums md:grid-cols-4">
            <LiveFigure href="/live-map" label={t("home.activeOrders")} value={String(summary.live.active_orders)} />
            <LiveFigure
              href="/drivers"
              label={t("home.onlineDrivers")}
              value={String(summary.live.online_drivers)}
              hint={t("lmap.freeDrivers", { count: summary.live.free_drivers })}
            />
            <LiveFigure
              label={t("home.averageDelivery")}
              value={today.average_delivery_minutes === null ? "—" : t("home.minutes", { minutes: today.average_delivery_minutes })}
              hint={vs(compare(today.average_delivery_minutes, before.average_delivery_minutes, false))?.text ?? t("home.noDeliveriesYet")}
            />
            <LiveFigure
              href="/live-map?late=1"
              label={t("home.lateOrders")}
              value={String(summary.live.late_orders)}
              alert={summary.live.late_orders > 0}
              hint={t("home.lateHint")}
            />
          </dl>
        </div>
        <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
          <Stat label={t("home.ordersToday")} value={String(today.orders)} delta={vs(compare(today.orders, before.orders, true))} href="/orders" />
          <Stat
            label={t("home.gmv")}
            value={money(today.gmv_minor, currency)}
            delta={vs(compare(today.gmv_minor, before.gmv_minor, true))}
            hint={t("home.gmvHint")}
          />
          <Stat
            label={t("home.cancellations")}
            value={String(today.cancelled)}
            delta={vs(compare(today.cancelled, before.cancelled, false))}
            tone={today.cancelled > before.cancelled && today.cancelled > 0 ? "warn" : undefined}
          />
          <Stat
            label={t("home.supportQueue")}
            value={String(summary.support.open_cases + summary.support.waiting_chats)}
            hint={t("home.supportHint", { cases: summary.support.open_cases, chats: summary.support.waiting_chats })}
            href={can("admin.support.manage") ? "/support" : undefined}
            tone={summary.support.waiting_chats > 0 ? "warn" : undefined}
          />
        </div>
      </section>

      <div className="grid gap-4 lg:grid-cols-3">
        <div className="lg:col-span-2">
          <Card title={t("home.byHour")} description={t("home.byHourHint", { day: weekday })}>
            <HourlyBars
              today={summary.by_hour.today}
              compare={summary.by_hour.same_day_last_week}
              labels={{
                today: t("live.today"),
                compare: t("home.lastWeekDay", { day: weekday }),
                empty: t("home.noOrdersYet"),
                table: t("chart.showTable"),
                hour: t("home.hour"),
                hourLabel,
              }}
            />
          </Card>
        </div>

        <Card title={t("home.needsAction")} description={open.length === 0 ? t("home.allClear") : t("home.needsActionHint", { count: open.length })} flush>
          <ul className="divide-y divide-line" data-testid="problems">
            {open.map((p) => (
              <li key={p.id}>
                <Link href={p.href} className="flex min-h-12 items-center justify-between gap-3 px-4 py-2 hover:bg-muted/50 sm:px-6">
                  <span className="flex items-center gap-2 text-sm">
                    <span aria-hidden="true" className={`h-2 w-2 shrink-0 rounded-full ${p.tone === "bad" ? "bg-red-600" : p.tone === "warn" ? "bg-amber-500" : "bg-sky-500"}`} />
                    {t(`problem.${p.id}` as MessageKey, { count: p.count })}
                  </span>
                  <Pill tone={p.tone}>{p.count}</Pill>
                </Link>
              </li>
            ))}
          </ul>
          {clear.length > 0 && (
            <details className="border-t border-line px-4 py-3 text-sm sm:px-6">
              <summary className="text-black/60">{t("home.checkedClear", { count: clear.length })}</summary>
              <ul className="mt-2 space-y-1 text-black/60">
                {clear.map((p) => (
                  <li key={p.id}>
                    <Link href={p.href} className="hover:text-ink hover:underline">
                      {t(`problem.${p.id}` as MessageKey, { count: 0 })}
                    </Link>
                  </li>
                ))}
              </ul>
            </details>
          )}
        </Card>
      </div>

      {(summary.escalated ?? []).length > 0 && (
        <Card title={t("home.escalatedList")} description={t("home.escalatedHint")}>
          <ul className="divide-y divide-line">
            {(summary.escalated ?? []).map((o) => (
              <li key={o.delivery_id} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                <span>
                  <Link href={`/deliveries/${o.delivery_id}`} className="font-medium hover:underline">
                    {o.order_reference ?? o.delivery_id}
                  </Link>
                  <span className="ml-2 text-black/60">{o.restaurant}</span>
                </span>
                <span className="flex items-center gap-2">
                  <Pill tone="bad">{t(`lmap.late_${o.reason === "no_driver" ? "no_driver" : "stuck"}` as MessageKey, {
                    duration: waitLength(o.escalated_at ? (Date.parse(summary.generated_at) - Date.parse(o.escalated_at)) / 60000 : 0, locale),
                  })}</Pill>
                </span>
              </li>
            ))}
          </ul>
        </Card>
      )}

      {summary.late_orders.length > 0 && (
        <Card
          title={t("home.lateList")}
          action={
            <Link href="/live-map?late=1" className="text-sm font-medium text-brand-text hover:underline">
              {t("home.seeAllLate", { count: summary.live.late_orders })}
            </Link>
          }
        >
          <ul className="divide-y divide-line">
            {summary.late_orders.map((o) => (
              <li key={o.delivery_id} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                <span>
                  <Link href={`/deliveries/${o.delivery_id}`} className="font-medium hover:underline">
                    {o.order_reference ?? o.delivery_id}
                  </Link>
                  <span className="ml-2 text-black/60">{o.restaurant}</span>
                </span>
                <Pill tone="bad">{t(`lmap.late_${o.late_reason ?? "stuck"}` as MessageKey, { duration: waitLength(o.minutes_late, locale) })}</Pill>
              </li>
            ))}
          </ul>
        </Card>
      )}

      <div className="grid gap-4 lg:grid-cols-3">
        <div className="lg:col-span-2">
          <Card
            title={t("live.revenueTrend")}
            action={
              <span className="text-sm tabular-nums text-black/60">
                <span className="font-semibold text-ink">{money(trend.reduce((s, d) => s + d.revenue_centimes, 0), dashboard.currency ?? currency)}</span>
                {" · "}
                {t("live.ordersCount", { count: trend.reduce((s, d) => s + d.orders, 0) })}
              </span>
            }
          >
            <DailyBars
              points={trend.map((d) => ({ date: d.date, value: d.revenue_centimes }))}
              format={(v) => money(v, dashboard.currency ?? currency)}
              formatDate={(d) => dayLabel(d, locale)}
              todayLabel={t("live.today")}
              emptyLabel={t("live.noSales")}
              tableLabel={t("chart.showTable")}
              columns={[t("chart.day"), t("chart.revenue")]}
            />
          </Card>
        </div>

        <Card title={t("live.topRestaurants")}>
          <RankedBars
            rows={(dashboard.top_restaurants ?? []).map((r) => ({
              label: r.name,
              value: r.revenue_centimes,
              detail: money(r.revenue_centimes, dashboard.currency ?? currency),
            }))}
            emptyLabel={t("live.noSales")}
          />
        </Card>
      </div>

      <Card title={t("home.restaurantsToday")} description={t("home.restaurantsTodayHint")} flush>
        {(dashboard.restaurants_today ?? []).length === 0 ? (
          <p className="px-5 pb-5 text-sm text-ink-muted">{t("live.noSales")}</p>
        ) : (
          <Table
            head={
              <tr>
                <th>{t("home.restaurant")}</th>
                <th className="text-right">{t("home.ordersToday")}</th>
                <th className="text-right">{t("home.salesToday")}</th>
                <th className="text-right">{t("home.refusedToday")}</th>
                <th className="text-right">{t("home.prepToday")}</th>
                <th className="text-right">{t("home.sales14")}</th>
              </tr>
            }
          >
            {(dashboard.restaurants_today ?? []).map((r) => (
              <tr key={r.name}>
                <td>
                  <Who name={r.name} />
                </td>
                <td className="text-right tabular-nums">{r.orders_today}</td>
                <td className="text-right font-semibold tabular-nums">{money(r.sales_today_centimes, r.currency)}</td>
                <td className={`text-right tabular-nums ${r.refused_today > 0 ? "font-semibold text-danger" : "text-ink-muted"}`}>{r.refused_today}</td>
                <td className="text-right tabular-nums text-ink-muted">{r.average_prep_minutes === null ? "—" : t("home.minutes", { minutes: r.average_prep_minutes })}</td>
                <td className="text-right tabular-nums">{money(r.sales_14_days_centimes, r.currency)}</td>
              </tr>
            ))}
          </Table>
        )}
      </Card>

      <Card title={t("home.platform")} description={t("home.platformHint")}>
        <dl className="grid gap-x-6 gap-y-4 text-sm sm:grid-cols-3 lg:grid-cols-6">
          {(
            [
              ["home.inFlight", dashboard.deliveries.in_flight],
              ["home.acceptance", dashboard.dispatch.acceptance_rate === null ? "—" : `${dashboard.dispatch.acceptance_rate}%`],
              ["home.staleDrivers", dashboard.drivers.stale_location],
              ["home.activeRestaurants", dashboard.restaurants.active],
              ["home.runningPromotions", dashboard.promotions.active],
              ["src_page.driver_payouts_today", money(dashboard.earnings.paid_today_centimes, dashboard.currency ?? currency)],
            ] as const
          ).map(([label, value]) => (
            <div key={label}>
              <dt className="text-xs font-medium text-black/60">{t(label)}</dt>
              <dd className="mt-1 text-lg font-semibold tabular-nums text-ink">{String(value)}</dd>
            </div>
          ))}
        </dl>
      </Card>
    </>
  );
}

/** One figure on the "right now" panel; the whole figure opens the page behind it. */
function LiveFigure({ label, value, hint, href, alert = false }: { label: string; value: string; hint?: string; href?: string; alert?: boolean }) {
  return (
    <div className={`relative -m-2 flex flex-col rounded-xl p-2 ${href ? "hover:bg-[var(--tl-nav-hover)]" : ""}`}>
      <dt className="order-2 mt-2 text-[13px] text-[var(--tl-nav-text)]">
        {href ? (
          <Link href={href} className="after:absolute after:inset-0 after:rounded-xl">
            {label}
          </Link>
        ) : (
          label
        )}
      </dt>
      <dd className={`order-1 m-0 text-[34px] font-semibold leading-none tracking-[-0.03em] ${alert ? "text-[#ff7a7f]" : "text-white"}`}>{value}</dd>
      {hint && <dd className="order-3 m-0 mt-0.5 text-xs text-[#9aa0a8]">{hint}</dd>}
    </div>
  );
}
