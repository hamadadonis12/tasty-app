import Link from "next/link";

import { Card, Empty, Pill, Table } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, api } from "@/lib/api";
import type { ExpiringDocument } from "@/lib/types";
import { getT } from "@/lib/i18n/server";
import { codeLabel } from "@/lib/labels";

export const dynamic = "force-dynamic";

/**
 * Driver documents that expire soon or have expired (audit G-121).
 *
 * Drivers are reminded 30, 7 and 1 days before; on the day a required one
 * runs out they are taken off the road until a renewal is approved. This is
 * the list to chase renewals from before that happens.
 */
export default async function ExpiringDocumentsPage({ searchParams }: { searchParams: Promise<{ days?: string }> }) {
  const t = await getT();
  const { days = "30" } = await searchParams;
  const within = Math.max(0, Math.min(365, Number(days) || 30));

  let rows: ExpiringDocument[];

  try {
    rows = await api<ExpiringDocument[]>(`/admin/drivers/documents/expiring?within_days=${within}`);
  } catch (error) {
    return <LoadFailure what={t("documents.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <Link href="/drivers" className="text-sm underline">
        {t("src_layout.drivers")}
      </Link>
      <h1 className="text-xl font-semibold">{t("documents.title")}</h1>

      <nav className="flex gap-3 text-sm">
        {[7, 30, 90].map((d) => (
          <Link key={d} href={`/drivers/documents?days=${d}`} className={d === within ? "font-semibold underline" : "text-black/70"}>
            {t("documents.within", { days: d })}
          </Link>
        ))}
      </nav>

      <Card title={t("documents.title")}>
        {rows.length === 0 ? (
          <Empty title={t("documents.none")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("documents.driver")}</th>
                <th className="py-2 pr-3">{t("documents.type")}</th>
                <th className="py-2 pr-3">{t("documents.expires")}</th>
                <th className="py-2 pr-3">{t("documents.state")}</th>
              </tr>
            }
          >
            {rows.map((row) => (
              <tr key={row.document_id}>
                <td className="py-2 pr-3">
                  {row.driver ? (
                    <Link href={`/drivers/${row.driver.id}`} className="underline">
                      {row.driver.name ?? "—"}
                    </Link>
                  ) : (
                    "—"
                  )}
                </td>
                <td className="py-2 pr-3">{codeLabel(t, "documentType", row.type)}</td>
                <td className="py-2 pr-3 tabular-nums">
                  {row.expires_on}
                  <span className="block text-xs text-black/60">
                    {row.expired ? t("documents.expiredAgo", { days: -row.days_left }) : t("documents.daysLeft", { days: row.days_left })}
                  </span>
                </td>
                <td className="py-2 pr-3">
                  {row.expired ? (
                    <Pill tone="bad">{row.required ? t("documents.offTheRoad") : t("documents.expired")}</Pill>
                  ) : (
                    <Pill tone="warn">{t("documents.soon")}</Pill>
                  )}
                  {row.renewal_pending && <span className="block text-xs">{t("documents.renewalPending")}</span>}
                </td>
              </tr>
            ))}
          </Table>
        )}
      </Card>
    </>
  );
}
