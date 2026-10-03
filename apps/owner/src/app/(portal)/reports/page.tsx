import { ApiError, api, money } from "@/lib/api";
import { Card, Empty, ErrorPanel, Stat } from "@/components/ui";
import { ownedRestaurants, selectedBranch } from "@/lib/session";
import type { Report } from "@/lib/types";

export const dynamic = "force-dynamic";

export default async function ReportsPage() {
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);

  let report: Report;

  try {
    report = await api<Report>(`/owner/branches/${branch.id}/reports`);
  } catch (error) {
    return (
      <ErrorPanel
        title="Could not load reports"
        detail={error instanceof ApiError ? error.message : "Unknown error."}
      />
    );
  }

  return (
    <>
      <h1 className="text-xl font-semibold">Reports · {branch.name}</h1>
      <p className="text-sm text-black/60">
        {new Date(report.from).toLocaleDateString("en-GB")} —{" "}
        {new Date(report.to).toLocaleDateString("en-GB")}
      </p>

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <Stat label="Placed" value={String(report.orders_placed)} />
        <Stat label="Delivered" value={String(report.orders_delivered)} />
        <Stat label="Cancelled" value={String(report.orders_cancelled)} />
        <Stat label="Revenue" value={money(report.revenue_centimes)} />
      </div>

      <Card title="By branch">
        {report.by_branch.length === 0 ? (
          <Empty title="Nothing in this period" />
        ) : (
          <table className="w-full text-sm">
            <thead>
              <tr className="text-left text-black/50">
                <th className="py-2">Branch</th>
                <th className="py-2 text-right">Orders</th>
                <th className="py-2 text-right">Revenue</th>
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
        Average order {money(report.average_order_centimes)}. Revenue counts delivered orders only.
      </p>
    </>
  );
}
