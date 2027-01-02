import Link from "next/link";

import { intlTag } from "@/lib/format";
import { ApiError, api, apiPage, money } from "@/lib/api";
import { Empty, ErrorPanel, Kpi, Pill, ReadOnlyNotice } from "@/components/ui";
import { myProfile, ownedRestaurants, selectedBranch } from "@/lib/session";
import type { Dashboard, Menu, OrderSummary, Report } from "@/lib/types";
import type { Review, ReviewsMeta } from "@/lib/portal-types";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

/** How far back the kitchen card, the best sellers and the comparison look. */
const TREND_DAYS = 14;

/** The hours the sales chart shows: a restaurant's day in Kinshasa. */
const FIRST_HOUR = 8;
const LAST_HOUR = 23;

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

type KitchenFigures = {
  answered: number;
  accepted: number;
  refused: number;
  accepted_share: number | null;
  timed: number;
  on_time: number;
  on_time_share: number | null;
  average_prep_minutes: number | null;
};

type HourFigure = { hour: number; orders: number; revenue_centimes: number };

/**
 * Today (portal design 2027, board "Restaurant today"): a sentence that says
 * how the day is going and what needs the owner, the kitchen board one click
 * away; today's sales by hour against the same day last week; how the kitchen
 * is doing; the best sellers and the latest reviews.
 */
export default async function DashboardPage() {
  const t = await getT();
  const locale = await getLocale();
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);
  const tag = intlTag(locale);

  if (branch.id === "") {
    return <Empty title={t("dashboard.noBranches")} detail={t("dashboard.noBranchesDetail")} />;
  }

  /*
   * Dates in Kinshasa time, like the API's "today" (audit OP-16). From
   * midnight to 1 am the UTC date was still yesterday, so the chart left
   * today out.
   */
  const now = new Date();
  const from = new Date(now.getTime() - (TREND_DAYS - 1) * 86_400_000);
  const lastWeek = new Date(now.getTime() - 7 * 86_400_000);
  const iso = (d: Date) => new Intl.DateTimeFormat("en-CA", { timeZone: "Africa/Kinshasa" }).format(d);
  const todayIso = iso(now);

  let dashboard: Dashboard;
  let orders: OrderSummary[];
  let trend: Report | null;
  let today: Report | null;
  let lastWeekDay: Report | null;
  let menu: Menu | null;
  let reviews: { items: Review[]; meta: ReviewsMeta } | null;

  try {
    [dashboard, orders, trend, today, lastWeekDay, menu, reviews] = await Promise.all([
      api<Dashboard>(`/owner/branches/${branch.id}/dashboard`),
      api<OrderSummary[]>(`/owner/branches/${branch.id}/orders`),
      // The figures are context, not the job: if a report fails the kitchen
      // still gets what needs it.
      api<Report>(`/owner/branches/${branch.id}/reports?from=${iso(from)}&to=${todayIso}`).catch(() => null),
      api<Report>(`/owner/branches/${branch.id}/reports?from=${todayIso}&to=${todayIso}`).catch(() => null),
      api<Report>(`/owner/branches/${branch.id}/reports?from=${iso(lastWeek)}&to=${iso(lastWeek)}`).catch(() => null),
      // Only for the best sellers' photos; one branch's menu.
      branch.isAll ? Promise.resolve(null) : api<Menu>(`/owner/branches/${branch.id}/menu`).catch(() => null),
      branch.isAll
        ? Promise.resolve(null)
        : apiPage<Review>(`/owner/branches/${branch.id}/reviews?filter=with_comment&page=1`)
            .then((answer) => ({ items: answer.items, meta: answer.meta as unknown as ReviewsMeta }))
            .catch(() => null),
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
   * reject.
   */
  const live = (orders ?? []).filter((order) => order.status !== "delivered" && order.status !== "cancelled");
  const waiting = live.filter((o) => o.status === "placed").length;
  const alerts = dashboard.alerts ?? [];

  const hour = Number(new Intl.DateTimeFormat("en-GB", { hour: "numeric", hourCycle: "h23", timeZone: "Africa/Kinshasa" }).format(now));
  const part = hour < 12 ? "Morning" : hour < 17 ? "Afternoon" : "Evening";
  const dateLine = new Intl.DateTimeFormat(tag, { weekday: "long", day: "numeric", month: "long", timeZone: "Africa/Kinshasa" }).format(now);
  const weekday = new Intl.DateTimeFormat(tag, { weekday: "long", timeZone: "Africa/Kinshasa" }).format(lastWeek);

  // Sales: today against the same weekday last week, up to the same hour.
  const todayRevenue = dashboard.revenue_today_centimes;
  const todayHours = ((today as unknown as { hourly?: HourFigure[] } | null)?.hourly ?? []) as HourFigure[];
  const lastWeekHours = ((lastWeekDay as unknown as { hourly?: HourFigure[] } | null)?.hourly ?? []) as HourFigure[];
  const lastWeekSoFar = lastWeekHours.filter((h) => h.hour <= hour).reduce((sum, h) => sum + h.revenue_centimes, 0);
  const change = todayRevenue !== null && lastWeekSoFar > 0 ? Math.round(((todayRevenue - lastWeekSoFar) / lastWeekSoFar) * 100) : null;
  const ordersToday = today?.orders_placed ?? dashboard.delivered_today + dashboard.cancelled_today + live.length;
  const averageToday = today && today.orders_delivered > 0 ? today.average_order_centimes : null;

  // From 08:00, or earlier when the first sale was earlier (a night shift).
  const firstSale = todayHours.find((h) => h.revenue_centimes > 0)?.hour;
  const firstHour = Math.min(FIRST_HOUR, firstSale ?? FIRST_HOUR);
  const chartHours = Array.from({ length: LAST_HOUR - firstHour + 1 }, (_, i) => firstHour + i).map((h) => ({
    hour: h,
    revenue: todayHours.find((x) => x.hour === h)?.revenue_centimes ?? 0,
    orders: todayHours.find((x) => x.hour === h)?.orders ?? 0,
  }));
  const peak = Math.max(0, ...chartHours.map((h) => h.revenue));
  const hasSales = peak > 0;

  // The kitchen over two weeks, with today's refusals.
  const kitchen = (trend as unknown as { kitchen?: KitchenFigures } | null)?.kitchen ?? null;
  const kitchenToday = (today as unknown as { kitchen?: KitchenFigures } | null)?.kitchen ?? null;
  // One rating on the page: the same all-time figure the reviews card and
  // the Reviews page show. The 14-day figure said "0 ratings" next to "1 review".
  const rating = trend?.current?.average_rating ?? null;
  const ratings = trend?.current?.ratings ?? 0;

  const photos = new Map<string, string>();
  for (const category of menu?.categories ?? []) {
    for (const item of category.items) if (item.image_url) photos.set(item.name.toLowerCase(), item.image_url);
  }
  const best = (trend?.top_items ?? []).slice(0, 4);
  const latest = (reviews?.items ?? []).slice(0, 3);
  const summary = reviews?.meta?.summary ?? null;

  const profile = await myProfile();
  const firstName = (profile?.name ?? "").split(/\s+/)[0] ?? "";
  const greeting = t(`today.greet${part}` as "today.greetMorning", { name: firstName });
  const unanswered = summary?.unanswered ?? 0;
  // "N things need you now": new orders, reviews without a reply, and the API's own alerts.
  const needs = [
    ...(waiting > 0 ? [{ text: t("today.newWaiting", { count: waiting }), href: "/orders" }] : []),
    ...(unanswered > 0 ? [{ text: t("today.reviewsWaiting", { count: unanswered }), href: "/reviews" }] : []),
    ...alerts.map((alert) => ({ text: alert.message, href: ALERT_LINKS[alert.type]?.href ?? "/" })),
  ];
  // Next Monday: when the weekly payout statement is made.
  const nextMonday = new Date(now);
  nextMonday.setUTCDate(now.getUTCDate() + ((8 - now.getUTCDay()) % 7 || 7));
  const openNow = live.length;
  const itemsPerOrder = today && today.orders_delivered > 0 ? (today as unknown as { average_items?: number }).average_items ?? null : null;

  return (
    <>
      <header className="flex flex-wrap items-end justify-between gap-4">
        <div className="min-w-0">
          <p className="text-[13px] font-semibold text-ink-muted">
            {dateLine}
            {branch.isAll ? "" : ` · ${branch.name}`}
          </p>
          <h1 className="tl-title mt-0.5">{greeting}</h1>
        </div>
        <div className="flex items-center gap-3">
          {dashboard.read_only && <Pill tone="warn">{t("common.readOnly")}</Pill>}
          <Link href="/orders" className="inline-flex min-h-10 items-center gap-2 rounded-[10px] bg-feature px-4 text-[13px] font-bold text-on-feature hover:opacity-90">
            {t("today.openBoard")} <span aria-hidden="true">→</span>
          </Link>
        </div>
      </header>

      {dashboard.read_only && <ReadOnlyNotice text={t("common.readOnlyNotice")} />}

      {needs.length > 0 ? (
        <section aria-label={t("today.needsYou")} className="flex items-center gap-4 rounded-panel bg-feature px-5 py-4 text-on-feature">
          <span className="tl-num inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-brand text-lg font-extrabold text-[#141414]">{needs.length}</span>
          <div className="min-w-0 flex-1">
            <p className="m-0 text-[15px] font-extrabold">{t("today.thingsNeedNow", { count: needs.length })}</p>
            <p className="m-0 truncate text-[13px] text-feature-muted">{needs.map((n) => n.text).join(" · ")}</p>
          </div>
          <Link href={needs[0]!.href} className="shrink-0 text-[13px] font-extrabold text-brand hover:underline">
            {t("today.go")}
          </Link>
        </section>
      ) : (
        <section className="rounded-panel border bg-surface px-5 py-4 text-[14px] font-semibold text-success">{t("today.allCaughtUp")}</section>
      )}

      <div className="grid grid-cols-2 gap-[14px] xl:grid-cols-4">
        <Kpi
          label={t("today.sales")}
          value={todayRevenue === null ? "—" : money(todayRevenue)}
          note={change === null ? null : t(change >= 0 ? "today.upOn" : "today.downOn", { percent: Math.abs(change), weekday })}
          trend={change === null ? null : change >= 0 ? "up" : "down"}
        />
        <Kpi label={t("today.orders")} value={String(ordersToday)} note={t("today.openNow", { count: openNow })} />
        <Kpi label={t("today.averageOrder")} value={averageToday === null ? "—" : money(averageToday)} note={itemsPerOrder === null ? null : t("today.itemsAverage", { count: itemsPerOrder })} />
        <Kpi
          label={t("today.rating")}
          value={(summary?.average ?? rating) == null ? "—" : `${Number(summary?.average ?? rating).toFixed(1)} ★`}
          note={t("today.fromRatings", { count: summary?.count ?? ratings })}
        />
      </div>

      <div className="grid gap-4 xl:grid-cols-[minmax(0,1.55fr)_minmax(0,1fr)] [&>*]:min-w-0">
        {/* Sales by hour today. */}
        <section aria-labelledby="sales-today" className="rounded-panel border bg-surface p-5">
          <div className="flex items-baseline justify-between gap-3">
            <h2 id="sales-today" className="text-base font-extrabold text-ink">
              {t("today.salesByHour")}
            </h2>
            <span className="text-xs font-semibold text-ink-subtle">FC</span>
          </div>
          <figure className="mt-5">
            <figcaption className="sr-only">{t("today.salesByHour")}</figcaption>
            <div className="flex h-44 items-end gap-1 sm:gap-2" role="list">
              {chartHours.filter((h) => h.hour <= hour + 1).map((h) => {
                const isNow = h.hour === hour;
                const top = hasSales && h.revenue === peak;
                const height = hasSales && h.revenue > 0 ? Math.max(4, Math.round((h.revenue / peak) * 100)) : 3;
                return (
                  <div key={h.hour} role="listitem" className="flex min-w-0 flex-1 flex-col items-center gap-2" aria-label={`${String(h.hour).padStart(2, "0")}:00, ${money(h.revenue)}`}>
                    <div className="flex h-40 w-full max-w-[64px] items-end">
                      <div
                        title={`${String(h.hour).padStart(2, "0")}:00 · ${money(h.revenue)} · ${t("today.ordersCount", { count: h.orders })}`}
                        className={`w-full rounded-t-md ${isNow ? "bg-[#e9e2da] dark:bg-ink-subtle/40" : top ? "bg-brand" : h.revenue > peak * 0.6 ? "bg-brand" : "bg-brand/40"}`}
                        style={{ height: `${height}%` }}
                      />
                    </div>
                    <span className="tl-num text-[11px] text-ink-subtle">{isNow ? t("today.now") : h.hour}</span>
                  </div>
                );
              })}
            </div>
            {!hasSales && <p className="mt-3 text-sm text-ink-muted">{t("dashboard.noSalesYet")}</p>}
          </figure>
        </section>

        {/* How the kitchen is doing. */}
        <section aria-labelledby="kitchen-doing" className="rounded-panel border bg-surface p-5">
          <h2 id="kitchen-doing" className="text-base font-extrabold text-ink">
            {t("today.kitchenDoing")}
          </h2>
          <p className="mt-0.5 text-xs text-ink-subtle">{t("today.lastDays", { days: TREND_DAYS })}</p>
          <div className="mt-4 space-y-4">
            <Health
              label={t("today.accepted")}
              share={kitchen?.accepted_share ?? null}
              good={0.95}
              note={kitchenToday && kitchenToday.refused > 0 ? t("today.refusedToday", { count: kitchenToday.refused }) : t("today.acceptedTarget")}
            />
            <Health
              label={t("today.onTime")}
              share={kitchen?.on_time_share ?? null}
              good={0.9}
              note={kitchen?.average_prep_minutes != null ? t("today.averagePrep", { minutes: kitchen.average_prep_minutes }) : t("today.noTimesYet")}
            />
          </div>
          <div className="mt-4 flex items-center justify-between border-t border-line pt-3 text-[13px]">
            <span className="text-ink-muted">{t("today.nextStatement")}</span>
            <span className="font-extrabold text-brand-text">
              {new Intl.DateTimeFormat(tag, { weekday: "long", day: "numeric", month: "short", timeZone: "UTC" }).format(nextMonday)}
            </span>
          </div>
          {live.length > 0 && (
            <div className="mt-4 border-t border-line pt-3">
              <Link href="/orders" className="flex items-center justify-between text-[13px] font-extrabold text-ink hover:underline">
                <span>{t("today.liveCount", { count: live.length })}</span>
                <span aria-hidden="true">→</span>
              </Link>
              <ul className="mt-2 space-y-1">
                {live.slice(0, 4).map((order) => (
                  <li key={order.id}>
                    <Link href={`/orders/${order.id}`} className="flex items-center gap-3 rounded-lg px-2 py-1.5 text-[13px] hover:bg-muted">
                      <span className="tl-num w-24 shrink-0 font-bold">{order.reference}</span>
                      <span className="min-w-0 flex-1 truncate text-ink-muted">
                        {[
                          order.customer_name ? t("dashboard.customerName", { name: order.customer_name }) : null,
                          order.driver?.display_name ? t("dashboard.driverName", { name: order.driver.display_name }) : null,
                        ]
                          .filter(Boolean)
                          .join(" · ")}
                      </span>
                      <span className="shrink-0 text-xs text-ink-subtle">{order.status_label}</span>
                    </Link>
                  </li>
                ))}
              </ul>
            </div>
          )}
        </section>

        {/* Selling best. */}
        <section aria-labelledby="best-sellers" className="rounded-panel border bg-surface p-5 xl:col-span-1">
          <div className="flex items-baseline justify-between gap-3">
            <h2 id="best-sellers" className="text-base font-extrabold text-ink">
              {t("today.sellingBest")}
            </h2>
            <span className="text-xs text-ink-subtle">{t("today.lastDays", { days: TREND_DAYS })}</span>
          </div>
          {best.length === 0 ? (
            <p className="mt-4 text-sm text-ink-muted">{t("dashboard.noSalesYet")}</p>
          ) : (
            <ol className="mt-3 divide-y divide-line border-t border-line">
              {best.map((item) => {
                const photo = photos.get(item.name.toLowerCase());
                return (
                  <li key={item.name} className="flex items-center gap-3 py-3">
                    {photo ? (
                      // eslint-disable-next-line @next/next/no-img-element -- served from the storage disk, any host
                      <img src={photo} alt="" className="h-11 w-11 shrink-0 rounded-xl object-cover" />
                    ) : (
                      <span
                        aria-hidden="true"
                        className="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-brand-soft font-semibold text-brand-text"
                      >
                        {item.name.charAt(0).toUpperCase()}
                      </span>
                    )}
                    <span className="min-w-0 flex-1 truncate font-semibold text-ink">{item.name}</span>
                    <span className="tl-num hidden shrink-0 text-sm text-ink-muted sm:inline">{t("dashboard.soldCount", { count: item.quantity })}</span>
                    <span className="tl-num shrink-0 sm:w-28 text-right text-sm font-semibold text-ink">{money(item.revenue_centimes, item.currency)}</span>
                  </li>
                );
              })}
            </ol>
          )}
        </section>

        {/* Latest reviews. */}
        <section aria-labelledby="latest-reviews" className="rounded-panel border bg-surface p-5">
          <div className="flex items-baseline justify-between gap-3">
            <h2 id="latest-reviews" className="text-base font-extrabold text-ink">
              {t("today.latestReviews")}
            </h2>
            {summary?.average != null && (
              <span className="tl-num text-sm text-ink-muted">
                <b className="font-semibold text-ink">{Number(summary.average).toFixed(1)}</b> <span className="text-brand">★</span>{" "}
                {t("today.fromCount", { count: summary.count })}
              </span>
            )}
          </div>
          {latest.length === 0 ? (
            <p className="mt-4 text-sm text-ink-muted">{t("today.noReviewsYet")}</p>
          ) : (
            <ul className="mt-3 space-y-2.5">
              {latest.map((review) => (
                <li key={review.id} className="rounded-xl bg-muted px-4 py-3">
                  <div className="flex items-center justify-between gap-3 text-sm">
                    <span className="flex items-center gap-2">
                      <span className="font-semibold text-ink">{review.order_reference ?? t("today.aCustomer")}</span>
                      <span className="text-brand" aria-label={t("today.stars", { count: review.score })}>
                        {"★".repeat(review.score)}
                        <span className="text-line-strong">{"★".repeat(Math.max(0, 5 - review.score))}</span>
                      </span>
                    </span>
                    {review.created_at && <span className="text-xs text-ink-subtle">{relative(review.created_at, tag)}</span>}
                  </div>
                  {review.comment && <p className="mt-1 line-clamp-2 text-sm text-ink">{review.comment}</p>}
                </li>
              ))}
            </ul>
          )}
          <Link href="/reviews" className="mt-4 inline-block text-sm font-semibold text-brand-text hover:underline">
            {t("today.allReviews")}
          </Link>
        </section>
      </div>
    </>
  );
}

/** One line of the kitchen card: what, the share, a bar, and a short note. */
function Health({ label, share, value, good, note }: { label: string; share: number | null; value?: string | null; good: number; note: string }) {
  const percent = share === null ? null : Math.round(share * 1000) / 10;
  const colour = share === null ? "bg-line" : share >= good ? "bg-success" : share >= good - 0.1 ? "bg-[#FFB020]" : "bg-danger";
  return (
    <div>
      <div className="flex items-baseline justify-between gap-3 text-sm">
        <span className="text-ink">{label}</span>
        <span className="tl-num font-extrabold text-ink">{value ?? (percent === null ? "—" : `${percent}%`)}</span>
      </div>
      <div aria-hidden="true" className="mt-2 h-1.5 rounded-full bg-muted">
        <div className={`h-1.5 rounded-full ${colour}`} style={{ width: `${share === null ? 0 : Math.max(2, Math.min(100, share * 100))}%` }} />
      </div>
      <p className="mt-1.5 text-xs text-ink-subtle">{note}</p>
    </div>
  );
}

/** "12 min ago", "3 h ago", or the date. */
function relative(isoDate: string, tag: string): string {
  const then = new Date(isoDate).getTime();
  const minutes = Math.round((Date.now() - then) / 60_000);
  const format = new Intl.RelativeTimeFormat(tag, { numeric: "auto", style: "short" });
  if (minutes < 60) return format.format(-Math.max(1, minutes), "minute");
  if (minutes < 24 * 60) return format.format(-Math.round(minutes / 60), "hour");
  if (minutes < 7 * 24 * 60) return format.format(-Math.round(minutes / 1440), "day");
  return new Intl.DateTimeFormat(tag, { day: "numeric", month: "short", timeZone: "Africa/Kinshasa" }).format(new Date(isoDate));
}
