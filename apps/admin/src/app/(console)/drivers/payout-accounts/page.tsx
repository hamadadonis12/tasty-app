import Link from "next/link";

import { Card, Empty, Pill, Table } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, apiPage, shortDateTime } from "@/lib/api";
import type { PayoutAccount } from "@/lib/driver-terms-types";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

const FILTERS = ["pending", "verified", "rejected", "all"] as const;
type Filter = (typeof FILTERS)[number];

/**
 * Payout accounts waiting for a check (tracker G-121).
 *
 * A driver who changes where they are paid is not paid there until someone
 * checks the account is theirs, and never sooner than 24 hours after the
 * change. Numbers are masked here; the full one is on each account's page,
 * for administrators allowed to verify, and every look is audited.
 */
export default async function PayoutAccountsPage({ searchParams }: { searchParams: Promise<{ status?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const { status = "pending" } = await searchParams;
  const shown: Filter = FILTERS.find((f) => f === status) ?? "pending";

  let rows: PayoutAccount[];

  try {
    ({ items: rows } = await apiPage<PayoutAccount>(`/admin/drivers/payout-accounts?status=${shown}`));
  } catch (error) {
    return <LoadFailure what={t("payout.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <Link href="/drivers" className="text-sm underline">
        {t("src_layout.drivers")}
      </Link>
      <h1 className="text-xl font-semibold">{t("payout.title")}</h1>

      <nav className="flex gap-3 text-sm">
        {FILTERS.map((s) => (
          <Link key={s} href={`/drivers/payout-accounts?status=${s}`} className={s === shown ? "font-semibold underline" : "text-black/70"}>
            {t(`payout.filter.${s}`)}
          </Link>
        ))}
      </nav>

      <Card title={t(`payout.filter.${shown}`)}>
        {rows.length === 0 ? (
          <Empty title={t("payout.none")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("documents.driver")}</th>
                <th className="py-2 pr-3">{t("payout.account")}</th>
                <th className="py-2 pr-3">{t("payout.changed")}</th>
                <th className="py-2 pr-3">{t("payout.usableFrom")}</th>
                <th className="py-2 pr-3">{t("documents.state")}</th>
              </tr>
            }
          >
            {rows.map((row) => (
              <tr key={row.id}>
                <td className="py-2 pr-3">
                  {row.driver?.id ? (
                    <Link href={`/drivers/${row.driver.id}`} className="underline">
                      {row.driver.name ?? "—"}
                    </Link>
                  ) : (
                    "—"
                  )}
                </td>
                <td className="py-2 pr-3">
                  <Link href={`/drivers/payout-accounts/${row.id}`} className="underline">
                    {row.label}
                  </Link>
                </td>
                <td className="py-2 pr-3 tabular-nums">{shortDateTime(row.submitted_at, locale)}</td>
                <td className="py-2 pr-3 tabular-nums">{shortDateTime(row.usable_from, locale)}</td>
                <td className="py-2 pr-3">
                  <Pill tone={row.state === "in_use" ? "good" : row.state === "pending" || row.state === "verified_waiting" ? "warn" : "neutral"}>
                    {t(`payout.state.${row.state}`)}
                  </Pill>
                </td>
              </tr>
            ))}
          </Table>
        )}
      </Card>
    </>
  );
}
