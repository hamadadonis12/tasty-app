import { ApiError, api, money } from "@/lib/api";
import { shortDate } from "@/lib/format";
import { Card, Empty, ErrorPanel, Stat } from "@/components/ui";
import { ownedRestaurants, selectedBranch } from "@/lib/session";
import type { Report } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

export default async function ReportsPage() {
  const t = await getT();
  const locale = await getLocale();
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);

  let report: Report;

  try {
    report = await api<Report>(`/owner/branches/${branch.id}/reports`);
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
      <p className="text-sm text-black/60">
        {shortDate(report.from, locale)} — {shortDate(report.to, locale)}
      </p>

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
              <tr className="text-left text-black/50">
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

      <p className="text-xs text-black/50">
        {t("reports.footnote", { amount: money(report.average_order_centimes) })}
      </p>
    </>
  );
}
