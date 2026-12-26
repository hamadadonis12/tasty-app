import Link from "next/link";

import { HourLines, Sparkline } from "@/components/overview-charts";
import { PageHeader } from "@/components/page";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, api, money } from "@/lib/api";
import { cityQuery } from "@/lib/city";
import { intlTag, waitLength } from "@/lib/format";
import type { Integrations } from "@/lib/integration-types";
import { compare, partOfDay, problems, PROBLEM_TAG, runningTotal, type DashboardSummary, type Delta } from "@/lib/overview";
import { currentUser } from "@/lib/session";
import type { Dashboard } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";

export const dynamic = "force-dynamic";

const PANEL = "rounded-2xl border bg-surface p-[18px]";
const TAG = {
  red: "bg-[#fce8e6] text-[#b3261e]",
  orange: "bg-[#fff0dd] text-[#9a4d00]",
  blue: "bg-[#e6effc] text-[#1d4f8c]",
} as const;

/**
 * The operations home, as the portal redesign draws it (Dec 2026): a
 * greeting, the day's four figures beside the same weekday last week, orders
 * by hour, what needs a person now, the zones and the best restaurants.
 *
 * Every figure is one the backend computed. If a call fails the page says
 * so, because a dashboard showing zeros looks exactly like a quiet afternoon.
 */
export default async function OverviewPage({ searchParams }: { searchParams: Promise<{ day?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const user = await currentUser();
  const permissions = user?.permissions ?? null;
  const can = (p: string) => permissions === null || permissions.includes(p);
  const yesterday = (await searchParams)?.day === "yesterday";
  const city = await cityQuery("&");

  let dashboard: Dashboard;
  let summary: DashboardSummary;

  try {
    [dashboard, summary] = await Promise.all([
      api<Dashboard>(`/admin/dashboard${city.replace("&", "?")}`),
      api<DashboardSummary>(`/admin/dashboard/summary?day=${yesterday ? "yesterday" : "today"}${city}`),
    ]);
  } catch (error) {
    return (
      <>
        <PageHeader title={t("src_layout.overview")} />
        <LoadFailure what={t("src_page.the_overview")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />
      </>
    );
  }

  // POS failures come from the integrations page's own call, for those who may open it.
  const pos = can("admin.partner.manage") ? await api<Integrations>("/admin/integrations").then((i) => i.connections, () => null) : null;

  const currency = summary.currency;
  const today = summary.today;
  const before = summary.same_day_last_week;
  const tag = intlTag(locale);
  const generated = new Date(summary.generated_at);
  const zoneOf = { timeZone: summary.timezone };
  const weekday = new Intl.DateTimeFormat(tag, { weekday: "long", ...zoneOf }).format(
    yesterday ? new Date(generated.getTime() - 86_400_000) : generated,
  );
  const dateLine = new Intl.DateTimeFormat(tag, { weekday: "long", day: "numeric", month: "long", ...zoneOf }).format(
    yesterday ? new Date(generated.getTime() - 86_400_000) : generated,
  );
  const hourNow = Number(new Intl.DateTimeFormat("en-GB", { hour: "2-digit", hourCycle: "h23", ...zoneOf }).format(generated));
  const firstName = (user?.name ?? "").trim().split(/\s+/)[0] ?? "";
  const cityName = summary.city_name ?? null;

  const vsText = (delta: Delta | null) =>
    delta === null
      ? null
      : delta.direction === "flat"
        ? t("home.same", { day: weekday })
        : delta.percent === null
          ? t("home.vsNone", { day: weekday })
          : t("ov.vs", { percent: `${Math.abs(delta.percent)}%`, day: weekday });

  // Cancelled share of the day's orders, and the change in points.
  const share = (d: { orders: number; cancelled: number }) => (d.orders === 0 ? null : (100 * d.cancelled) / d.orders);
  const cancelNow = share(today);
  const cancelBefore = share(before);
  const cancelPoints = cancelNow === null || cancelBefore === null ? null : Math.round((cancelNow - cancelBefore) * 10) / 10;
  const minutesFaster =
    today.average_delivery_minutes === null || before.average_delivery_minutes === null ? null : before.average_delivery_minutes - today.average_delivery_minutes;

  const hours = summary.by_hour.today;
  const busiest = hours.reduce((best, h) => (h.orders > best.orders ? h : best), { hour: 0, orders: -1 });
  const current = hours[hours.length - 1];

  // Needs you now: named late orders first, then refunds, then every other queue with something in it.
  const list = problems(summary, dashboard.attention ?? null, dashboard.deliveries.stuck, pos, permissions).filter((p) => p.count > 0);
  type Need = { key: string; tag: string; tone: keyof typeof TAG; title: string; detail?: string; href: string };
  const needs: Need[] = [];
  if (can("admin.delivery.view")) {
    for (const o of summary.late_orders.slice(0, 2)) {
      needs.push({
        key: `late-${o.delivery_id}`,
        tag: t("needs.tagLate"),
        tone: "red",
        title: t("needs.lateTitle", { reference: o.order_reference ?? "—", duration: waitLength(o.minutes_late, locale) }),
        detail: [o.restaurant, o.late_reason ? t(`needs.reason_${o.late_reason === "no_driver" ? "no_driver" : "stuck"}` as MessageKey) : null].filter(Boolean).join(" · "),
        href: `/deliveries/${o.delivery_id}`,
      });
    }
  }
  const refunds = summary.refunds_waiting;
  if (refunds && refunds.count > 0 && can("admin.finance.manage")) {
    needs.push({
      key: "refunds",
      tag: t("needs.tagRefund"),
      tone: "orange",
      title: t("needs.refundsTitle", { count: refunds.count }),
      detail: [refunds.oldest_minutes !== null ? t("needs.oldest", { duration: waitLength(refunds.oldest_minutes, locale) }) : null, money(refunds.amount_minor, currency)]
        .filter(Boolean)
        .join(" · "),
      href: "/refunds",
    });
  }
  for (const p of list) {
    // Late orders already named above, unless there are more of them.
    if (p.id === "late" && can("admin.delivery.view") && p.count <= Math.min(2, summary.late_orders.length)) continue;
    const look = PROBLEM_TAG[p.id] ?? { key: "needs.tagOther", tone: "blue" as const };
    needs.push({
      key: p.id,
      tag: t(look.key as MessageKey),
      tone: look.tone,
      title: t(`problem.${p.id}` as MessageKey, { count: p.count }),
      detail: p.id === "unassigned" ? t("lmap.freeDrivers", { count: summary.live.free_drivers }) : undefined,
      href: p.href,
    });
  }

  const dayIso = new Intl.DateTimeFormat("en-CA", { year: "numeric", month: "2-digit", day: "2-digit", ...zoneOf }).format(
    yesterday ? new Date(generated.getTime() - 86_400_000) : generated,
  );

  return (
    <>
      <PageHeader
        title={firstName ? t(`ov.greet_${partOfDay(hourNow)}` as MessageKey, { name: firstName }) : t("src_layout.overview")}
        description={[dateLine.charAt(0).toUpperCase() + dateLine.slice(1), cityName, yesterday ? null : t("ov.updated", { time: new Intl.DateTimeFormat(tag, { hour: "2-digit", minute: "2-digit", hourCycle: "h23", ...zoneOf }).format(generated) })]
          .filter(Boolean)
          .join(" · ")}
        actions={
          <>
            <div className="tl-seg" role="group" aria-label={t("ov.whichDay")}>
              <Link href="/" aria-current={yesterday ? undefined : "page"}>
                {t("live.today")}
              </Link>
              <Link href="/?day=yesterday" aria-current={yesterday ? "page" : undefined}>
                {t("ov.yesterday")}
              </Link>
            </div>
            {can("admin.order.view") && (
              <a href={`/exports/orders?from=${dayIso}&to=${dayIso}`} className="inline-flex h-10 items-center rounded-xl bg-primary px-3.5 text-[13px] font-bold text-on-primary hover:bg-primary-hover">
                {t("ov.download")}
              </a>
            )}
          </>
        }
      />

      <section aria-label={t("home.kpis")} className="grid grid-cols-1 gap-3.5 sm:grid-cols-2 xl:grid-cols-4">
        <Figure
          dark
          label={t(yesterday ? "ov.salesYesterday" : "ov.salesToday")}
          value={money(today.gmv_minor, currency)}
          change={vsText(compare(today.gmv_minor, before.gmv_minor, true))}
          delta={compare(today.gmv_minor, before.gmv_minor, true)}
          line={runningTotal(hours.map((h) => h.gmv_minor ?? 0))}
          color="#ff9930"
        />
        <Figure
          label={t(yesterday ? "ov.ordersYesterday" : "home.ordersToday")}
          value={String(today.orders)}
          change={vsText(compare(today.orders, before.orders, true))}
          delta={compare(today.orders, before.orders, true)}
          line={runningTotal(hours.map((h) => h.orders))}
          color="#ff9930"
          href={can("admin.order.view") ? "/orders" : undefined}
        />
        <Figure
          label={t("home.averageDelivery")}
          value={today.average_delivery_minutes === null ? "—" : t("home.minutes", { minutes: today.average_delivery_minutes })}
          change={
            minutesFaster === null
              ? today.average_delivery_minutes === null
                ? t("home.noDeliveriesYet")
                : t("home.vsNone", { day: weekday })
              : minutesFaster === 0
                ? t("home.same", { day: weekday })
                : t(minutesFaster > 0 ? "ov.faster" : "ov.slower", { minutes: Math.abs(minutesFaster) })
          }
          delta={minutesFaster === null || minutesFaster === 0 ? null : { percent: null, direction: minutesFaster > 0 ? "up" : "down", good: minutesFaster > 0 }}
          line={hours.map((h) => h.delivery_minutes ?? null).filter((v): v is number => v !== null)}
          color="#2da44e"
        />
        <Figure
          label={t("ov.cancelled")}
          value={cancelNow === null ? "—" : `${cancelNow.toLocaleString(tag, { maximumFractionDigits: 1 })}%`}
          change={
            cancelPoints === null
              ? null
              : cancelPoints === 0
                ? t("home.same", { day: weekday })
                : t(cancelPoints > 0 ? "ov.pointsHigher" : "ov.pointsLower", { points: Math.abs(cancelPoints).toLocaleString(tag) })
          }
          delta={cancelPoints === null || cancelPoints === 0 ? null : { percent: null, direction: cancelPoints > 0 ? "up" : "down", good: cancelPoints < 0 }}
          line={runningTotal(hours.map((h) => h.cancelled ?? 0))}
          color="#b3261e"
        />
      </section>

      <div className="grid gap-3.5 xl:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)]">
        <div className="flex min-w-0 flex-col gap-3.5">
          <section className={PANEL} aria-labelledby="ov-hours">
            <div className="mb-2.5 flex flex-wrap items-center gap-3">
              <div className="min-w-0 flex-1">
                <h2 id="ov-hours" className="m-0 text-base font-extrabold">
                  {t("home.byHour")}
                </h2>
                <p className="m-0 text-xs text-ink-muted">
                  {current && !yesterday
                    ? t(current.hour === busiest.hour && current.orders > 0 ? "ov.nowBusiest" : "ov.nowLine", {
                        time: `${String(current.hour).padStart(2, "0")}:00`,
                        count: current.orders,
                      })
                    : busiest.orders > 0
                      ? t("ov.busiestAt", { time: `${String(busiest.hour).padStart(2, "0")}:00`, count: busiest.orders })
                      : t("home.noOrdersYet")}
                </p>
              </div>
              <span className="flex gap-3 text-xs text-ink-muted">
                <span>
                  <b className="text-[#ff9930]" aria-hidden="true">━</b> {t(yesterday ? "ov.yesterday" : "live.today")}
                </span>
                <span>
                  <b className="text-[#c9c1b8]" aria-hidden="true">┅</b> {t("home.lastWeekDay", { day: weekday })}
                </span>
              </span>
            </div>
            <HourLines
              today={hours.map((h) => h.orders)}
              before={summary.by_hour.same_day_last_week.map((h) => h.orders)}
              nowHour={yesterday ? null : (current?.hour ?? null)}
              label={t("ov.hoursLabel", { count: today.orders })}
            />
            <div className="mt-1 flex justify-between text-[11px] text-ink-muted">
              {["00:00", "06:00", "12:00", "18:00", "23:00"].map((h) => (
                <span key={h}>{h}</span>
              ))}
            </div>
            <details className="mt-2 text-xs text-ink-muted">
              <summary className="cursor-pointer">{t("chart.showTable")}</summary>
              <table className="mt-2 w-full text-left tabular-nums">
                <thead>
                  <tr>
                    <th>{t("home.hour")}</th>
                    <th className="text-right">{t(yesterday ? "ov.yesterday" : "live.today")}</th>
                    <th className="text-right">{t("home.lastWeekDay", { day: weekday })}</th>
                  </tr>
                </thead>
                <tbody>
                  {summary.by_hour.same_day_last_week.map((h) => (
                    <tr key={h.hour}>
                      <td>{`${String(h.hour).padStart(2, "0")}:00`}</td>
                      <td className="text-right">{hours.find((x) => x.hour === h.hour)?.orders ?? "—"}</td>
                      <td className="text-right">{h.orders}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </details>
          </section>

          <div className="grid gap-3.5 md:grid-cols-2">
            <section className={PANEL} aria-labelledby="ov-zones">
              <h2 id="ov-zones" className="m-0 mb-1 text-base font-extrabold">
                {t("ov.zones")}
              </h2>
              {(summary.zones ?? []).length === 0 ? (
                <p className="m-0 py-3 text-[13px] text-ink-muted">{t("ov.noZones")}</p>
              ) : (
                <table className="w-full table-fixed border-collapse text-[13px] tabular-nums">
                  <thead>
                    <tr className="text-left text-[11px] font-semibold text-ink-muted">
                      <th className="pb-1 font-semibold">{t("ov.zone")}</th>
                      <th className="w-14 pb-1 font-semibold">{t("ov.live")}</th>
                      <th className="w-[70px] pb-1 font-semibold">{t("ov.delivery")}</th>
                      <th className="w-[120px] pb-1 font-semibold">{t("ov.onTime")}</th>
                    </tr>
                  </thead>
                  <tbody>
                    {(summary.zones ?? []).map((z) => {
                      const pct = z.on_time_percent;
                      const bar = pct === null ? "" : pct >= 90 ? "bg-[#2da44e]" : pct >= 80 ? "bg-[#ff9930]" : "bg-[#b3261e]";
                      return (
                        <tr key={z.zone} className="border-t border-[var(--kit-row)]">
                          <td className="truncate py-2 pr-2 font-bold" title={z.zone}>{z.zone}</td>
                          <td className="py-2">{z.live}</td>
                          <td className="py-2 text-ink-muted">{z.delivery_minutes === null ? "—" : t("home.minutes", { minutes: z.delivery_minutes })}</td>
                          <td className="py-2">
                            {pct === null ? (
                              <span className="text-ink-muted">—</span>
                            ) : (
                              <span className="flex items-center gap-2">
                                <span className="h-1.5 flex-1 rounded-full bg-[var(--kit-row)]">
                                  <span className={`block h-full rounded-full ${bar}`} style={{ width: `${pct}%` }} />
                                </span>
                                <span className="text-xs font-bold">{pct}%</span>
                              </span>
                            )}
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              )}
            </section>

            <section className={PANEL} aria-labelledby="ov-top">
              <h2 id="ov-top" className="m-0 mb-1 text-base font-extrabold">
                {t(yesterday ? "ov.topYesterday" : "ov.topToday")}
              </h2>
              {(summary.top_restaurants ?? []).length === 0 ? (
                <p className="m-0 py-3 text-[13px] text-ink-muted">{t("live.noSales")}</p>
              ) : (
                <ul className="m-0 list-none p-0">
                  {(summary.top_restaurants ?? []).map((r) => (
                    <li key={r.name} className="flex items-center gap-2.5 border-t border-[var(--kit-row)] py-2">
                      <span aria-hidden="true" className="inline-flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-full bg-[#efe6dc] text-[11px] font-extrabold text-[#141414]">
                        {initialsOf(r.name)}
                      </span>
                      <span className="min-w-0 flex-1">
                        <span className="block truncate text-[13px] font-bold">{r.name}</span>
                        <span className="block truncate text-xs text-ink-muted">{[r.zone, t("live.ordersCount", { count: r.orders })].filter(Boolean).join(" · ")}</span>
                      </span>
                      <b className="text-[13px] tabular-nums">{money(r.gmv_minor, currency)}</b>
                    </li>
                  ))}
                </ul>
              )}
            </section>
          </div>
        </div>

        <section className={`${PANEL} flex flex-col`} aria-labelledby="ov-needs">
          <div className="mb-1 flex items-center">
            <h2 id="ov-needs" className="m-0 flex-1 text-base font-extrabold">
              {t("ov.needs")}
            </h2>
            {needs.length > 0 && (
              <span className={`inline-flex items-center gap-1.5 rounded-full px-2.5 py-[3px] text-xs font-bold ${TAG.red}`}>
                <span aria-hidden="true" className="h-1.5 w-1.5 rounded-full bg-current" />
                {t("ov.open", { count: needs.length })}
              </span>
            )}
          </div>
          {needs.length === 0 ? (
            <p className="m-0 py-4 text-[13px] text-ink-muted">{t("home.allClear")}</p>
          ) : (
            <ul className="m-0 list-none p-0" data-testid="problems">
              {needs.slice(0, 7).map((n, i) => (
                <li key={n.key} className={`flex gap-3 py-[11px] ${i > 0 ? "border-t border-[var(--kit-row)]" : ""}`}>
                  <span className="w-24 shrink-0">
                    <span className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2.5 py-[3px] text-xs font-bold ${TAG[n.tone]}`}>
                      <span aria-hidden="true" className="h-1.5 w-1.5 rounded-full bg-current" />
                      {n.tag}
                    </span>
                  </span>
                  <span className="min-w-0 flex-1">
                    <span className="block text-[13px] font-bold">{n.title}</span>
                    {n.detail && <span className="block text-xs text-ink-muted">{n.detail}</span>}
                  </span>
                  <Link href={n.href} className="text-xs font-bold text-ink hover:underline">
                    {t("ov.openItem")}
                  </Link>
                </li>
              ))}
            </ul>
          )}
          {needs.length > 7 && <p className="m-0 pt-1 text-xs text-ink-muted">{t("ov.more", { count: needs.length - 7 })}</p>}
          <div className="min-h-3 flex-1" />
          <dl className="m-0 grid grid-cols-3 gap-2 rounded-[14px] bg-[#141414] px-4 py-3.5 text-center text-white">
            {(
              [
                ["ov.liveOrders", summary.live.active_orders, "/live-map"],
                ["home.onlineDrivers", summary.live.online_drivers, "/drivers"],
                ["ov.restaurantsOpen", summary.restaurants_open ?? dashboard.restaurants.active, "/restaurants"],
              ] as const
            ).map(([label, value, href]) => (
              <div key={label} className="relative flex flex-col">
                <dd className="order-1 m-0 text-[22px] font-extrabold tabular-nums">{value}</dd>
                <dt className="order-2 text-[11px] text-[#bdb4aa]">
                  <Link href={href} className="after:absolute after:inset-0">
                    {t(label)}
                  </Link>
                </dt>
              </div>
            ))}
          </dl>
        </section>
      </div>
    </>
  );
}

function initialsOf(name: string): string {
  return (
    name
      .split(/\s+/)
      .filter((w) => /^[\p{L}\p{N}]/u.test(w))
      .slice(0, 2)
      .map((w) => w[0]!.toUpperCase())
      .join("") || "·"
  );
}

/** One of the day's four figures, with its change against last week and a small line. */
function Figure({
  label,
  value,
  change,
  delta,
  line,
  color,
  dark = false,
  href,
}: {
  label: string;
  value: string;
  change: string | null;
  delta: Delta | null;
  line: number[];
  color: string;
  dark?: boolean;
  href?: string;
}) {
  const good = delta?.good;
  const tone = good === true ? (dark ? "text-[#7be09a]" : "text-[#1b7a3a]") : good === false ? (dark ? "text-[#ff8a80]" : "text-[#b3261e]") : dark ? "text-[#bdb4aa]" : "text-ink-muted";
  const arrow = delta === null || delta.direction === "flat" ? "" : delta.direction === "up" ? "▲ " : "▼ ";
  return (
    <section className={`relative flex flex-col gap-1.5 rounded-2xl px-[18px] py-4 ${dark ? "bg-[#141414] text-white" : "border bg-surface"}`}>
      <h2 className={`m-0 text-[13px] font-semibold ${dark ? "text-[#bdb4aa]" : "text-ink-muted"}`}>
        {href ? (
          <Link href={href} className="after:absolute after:inset-0 after:rounded-2xl">
            {label}
          </Link>
        ) : (
          label
        )}
      </h2>
      <div className="flex items-end justify-between gap-2">
        <div className="min-w-0">
          <p className="m-0 whitespace-nowrap text-[26px] font-extrabold leading-[1.1] tracking-[-0.6px] tabular-nums">{value}</p>
          {change && <p className={`m-0 mt-1 text-xs font-bold ${tone}`}>{arrow + change}</p>}
        </div>
        <Sparkline values={line} color={color} />
      </div>
    </section>
  );
}
