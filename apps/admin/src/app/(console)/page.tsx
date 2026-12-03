import Link from "next/link";

import { DailyBars, RankedBars } from "@/components/charts";
import { Card, Pill, Stat, StatRow } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, api, money } from "@/lib/api";
import { dayLabel } from "@/lib/format";
import type { Dashboard } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

/**
 * What is happening on the platform right now.
 *
 * Every figure is one the backend computed. Nothing on this page is derived in
 * the browser, and nothing is a placeholder - if the call fails the page says
 * the call failed, because a dashboard showing zeros is indistinguishable from
 * a quiet afternoon.
 */
export default async function OverviewPage() {
  const t = await getT();
  const locale = await getLocale();
  let dashboard: Dashboard;

  try {
    dashboard = await api<Dashboard>("/admin/dashboard");
  } catch (error) {
    return (
      <LoadFailure
        what={t("src_page.the_overview")}
        detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")}
      />
    );
  }

  const { orders, deliveries, drivers, dispatch, restaurants, promotions, earnings } = dashboard;
  const trend = dashboard.trend ?? [];
  // Every money figure is in one currency; the others are listed apart and
  // never added in (audit G-122).
  const currency = dashboard.currency ?? "CDF";
  const trendRevenue = trend.reduce((sum, d) => sum + d.revenue_centimes, 0);
  const otherPayouts = Object.entries(earnings.paid_today_by_currency ?? {}).filter(([c]) => c !== currency);
  const trendOrders = trend.reduce((sum, d) => sum + d.orders, 0);

  return (
    <>
      <div className="flex items-center justify-between gap-3">
        <h1 className="text-xl font-semibold">{t("src_layout.overview")}</h1>
        <p className="text-xs text-black/65">{t("src_page.every_figure_comes_from_the_api")}</p>
      </div>

      <StatRow>
        <Stat label={t("src_page.live_orders")} value={String(orders.live)} />
        <Stat label={t("src_page.delivered_today")} value={String(orders.delivered_today)} />
        <Stat label={t("src_page.cancelled_today")} value={String(orders.cancelled_today)} />
        <Stat
          label={t("src_page.driver_payouts_today")}
          value={money(earnings.paid_today_centimes, currency)}
          hint={[t("manual.entries", { count: earnings.entries_today }), ...otherPayouts.map(([c, v]) => money(Number(v), c))].join(" · ")}
        />
      </StatRow>

      {/* Work waiting for a person (audits G-118, G-120, G-121, G-131). */}
      {dashboard.attention && (
        <Card title={t("ops.attention")}>
          <ul className="grid gap-2 text-sm sm:grid-cols-3">
            {(
              [
                ["/delivery-failures", "ops.attention.failed", dashboard.attention.failed_deliveries],
                ["/risk", "ops.attention.flags", dashboard.attention.risk_flags],
                ["/risk", "ops.attention.held", dashboard.attention.orders_on_hold],
                ["/applications", "ops.attention.applications", dashboard.attention.restaurant_applications],
                ["/restaurants?status=pending", "ops.attention.readyToOpen", dashboard.attention.restaurants_ready_to_open],
                ["/drivers/documents?days=14", "ops.attention.documents", dashboard.attention.documents_expiring],
              ] as const
            ).map(([href, label, count]) => (
              <li key={label}>
                <Link href={href} className={Number(count) > 0 ? "font-semibold underline" : "text-black/60 underline"}>
                  {t(label, { count: Number(count) })}
                </Link>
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
                <span className="font-semibold text-black">{money(trendRevenue, currency)}</span>
                {" · "}
                {t("live.ordersCount", { count: trendOrders })}
              </span>
            }
          >
            <DailyBars
              points={trend.map((d) => ({ date: d.date, value: d.revenue_centimes }))}
              format={(v) => money(v, currency)}
              formatDate={(d) => dayLabel(d, locale)}
              todayLabel={t("live.today")}
              emptyLabel={t("live.noSales")}
            />
          </Card>
        </div>

        <Card title={t("live.topRestaurants")}>
          <RankedBars
            rows={(dashboard.top_restaurants ?? []).map((r) => ({
              label: r.name,
              value: r.revenue_centimes,
              detail: money(r.revenue_centimes, currency),
            }))}
            emptyLabel={t("live.noSales")}
          />
        </Card>
      </div>

      <Card
        title={t("src_c_dispatch_button.dispatch")}
        action={
          <Link href="/deliveries" className="text-sm font-medium underline">
            {t("src_page.all_deliveries")}
          </Link>
        }
      >
        <StatRow>
          <Stat label={t("src_page.in_flight")} value={String(deliveries.in_flight)} />
          <Stat
            label={t("src_page.stuck")}
            value={String(deliveries.stuck)}
            hint={t("src_page.no_stage_change_for_too_long")}
          />
          <Stat
            label={t("src_page.unassigned")}
            value={String(deliveries.unassigned)}
            hint={t("src_page.waiting_for_a_driver")}
          />
          <Stat
            label={t("src_page.acceptance_rate")}
            value={dispatch.acceptance_rate === null ? "—" : `${dispatch.acceptance_rate}%`}
            hint={t("manual.offersToday", { accepted: dispatch.accepted_today, offers: dispatch.offers_today })}
          />
        </StatRow>

        {(deliveries.stuck > 0 || deliveries.unassigned > 0) && (
          <p className="mt-3 text-sm">
            <Pill tone="warn">{t("src_page.needs_attention")}</Pill>{" "}
            <Link href="/deliveries?stuck=1" className="underline">
              {t("src_page.open_the_ones_that_are_not_moving")}
            </Link>
          </p>
        )}

        {dispatch.failed_attempts_today > 0 && (
          <p className="mt-2 text-sm text-black/70">
            {t("manual.failedAttempts", { count: dispatch.failed_attempts_today })}
          </p>
        )}
      </Card>

      <div className="grid gap-4 md:grid-cols-2">
        <Card
          title={t("src_layout.drivers")}
          action={
            <Link href="/drivers" className="text-sm font-medium underline">
              {t("src_page.manage")}
            </Link>
          }
        >
          <StatRow>
            <Stat label={t("src_page.online")} value={String(drivers.online)} />
            <Stat label={t("src_page.offline")} value={String(drivers.offline)} />
            <Stat label={t("src_page.awaiting_kyc")} value={String(drivers.awaiting_kyc)} />
            <Stat
              label={t("src_page.stale_location")}
              value={String(drivers.stale_location)}
              hint={t("src_page.invisible_to_dispatch")}
            />
          </StatRow>

          {drivers.awaiting_kyc > 0 && (
            <p className="mt-3 text-sm">
              <Link href="/drivers?kyc_status=pending" className="underline">
                {t("manual.waitingVerification", { count: drivers.awaiting_kyc })}
              </Link>
            </p>
          )}
        </Card>

        <Card
          title={t("src_page.restaurants_and_promotions")}
          action={
            <Link href="/restaurants" className="text-sm font-medium underline">
              {t("src_page.manage")}
            </Link>
          }
        >
          <StatRow>
            <Stat label={t("src_page.active")} value={String(restaurants.active)} />
            <Stat label={t("src_page.pending")} value={String(restaurants.pending)} />
            <Stat label={t("src_page.suspended")} value={String(restaurants.suspended)} />
            <Stat
              label={t("src_layout.promotions")}
              value={String(promotions.active)}
              hint={t("manual.scheduled", { count: promotions.scheduled })}
            />
          </StatRow>
        </Card>
      </div>
    </>
  );
}
