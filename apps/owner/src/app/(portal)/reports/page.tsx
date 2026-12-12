import { ApiError, api, money } from "@/lib/api";
import { shortDate } from "@/lib/format";
import { Card, Empty, ErrorPanel, Stat } from "@/components/ui";
import { ownedRestaurants, selectedBranch } from "@/lib/session";
import type { Report } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

const DAY = /^\d{4}-\d{2}-\d{2}$/;

export default async function ReportsPage({
  searchParams,
}: {
  searchParams: Promise<{ from?: string; to?: string }>;
}) {
  const params = await searchParams;
  // A chosen period (audit NF-129); the API's last 30 days otherwise.
  const from = params.from && DAY.test(params.from) ? params.from : undefined;
  const to = params.to && DAY.test(params.to) ? params.to : undefined;
  const t = await getT();
  const locale = await getLocale();
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);

  let report: Report;

  try {
    const query = new URLSearchParams();
    if (from) query.set("from", from);
    if (to) query.set("to", to);
    report = await api<Report>(`/owner/branches/${branch.id}/reports${query.size > 0 ? `?${query}` : ""}`);
  } catch (error) {
    return (
      <ErrorPanel
        title={t("reports.loadFailed")}
        detail={error instanceof ApiError ? error.message : t("common.unknownError")}
      />
    );
  }

  return (
    <>
      <h1 className="text-xl font-semibold">{t("reports.title", { branch: branch.name })}</h1>
      <form method="get" className="flex flex-wrap items-end gap-2 text-sm">
        <label className="flex flex-col">
          <span className="text-black/65">{t("reports.from")}</span>
          <input type="date" name="from" defaultValue={report.from.slice(0, 10)} className="min-h-11 rounded-xl border border-black/15 bg-white px-3" />
        </label>
        <label className="flex flex-col">
          <span className="text-black/65">{t("reports.to")}</span>
          <input type="date" name="to" defaultValue={report.to.slice(0, 10)} className="min-h-11 rounded-xl border border-black/15 bg-white px-3" />
        </label>
        <button type="submit" className="min-h-11 rounded-xl bg-primary px-4 font-semibold text-on-primary">
          {t("reports.show")}
        </button>
        <span className="pb-3 text-black/60">
          {shortDate(report.from, locale)} — {shortDate(report.to, locale)}
        </span>
      </form>

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <Stat label={t("reports.placed")} value={String(report.orders_placed)} />
        <Stat label={t("reports.delivered")} value={String(report.orders_delivered)} />
        <Stat label={t("reports.cancelled")} value={String(report.orders_cancelled)} />
        <Stat label={t("reports.revenue")} value={money(report.revenue_centimes)} />
      </div>

      <Card title={t("reports.byBranch")}>
        {report.by_branch.length === 0 ? (
          <Empty title={t("reports.nothing")} />
        ) : (
          <table className="w-full text-sm">
            <thead>
              <tr className="text-left text-black/65">
                <th className="py-2">{t("reports.branch")}</th>
                <th className="py-2 text-right">{t("reports.orders")}</th>
                <th className="py-2 text-right">{t("reports.revenue")}</th>
              </tr>
            </thead>
            <tbody>
              {report.by_branch.map((row) => (
                <tr key={row.branch} className="border-t border-black/10">
                  <td className="py-2">{row.branch}</td>
                  <td className="py-2 text-right tabular-nums">{row.orders}</td>
                  <td className="py-2 text-right tabular-nums">{money(row.revenue_centimes)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </Card>

      <Card title={t("reports.cancellations")}>
        {report.cancellations.length === 0 ? (
          <Empty title={t("reports.noCancellations")} />
        ) : (
          <table className="w-full text-sm">
            <tbody>
              {report.cancellations.map((row) => (
                <tr key={row.reason} className="border-t border-black/10 first:border-0">
                  <td className="py-2">{row.reason}</td>
                  <td className="py-2 text-right tabular-nums">{row.count}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </Card>

      <p className="text-xs text-black/65">
        {t("reports.footnote", { amount: money(report.average_order_centimes) })}
      </p>
    </>
  );
}
