import Link from "next/link";

import { Card, Empty, Pill, Table } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, apiPage, shortDateTime } from "@/lib/api";
import type { MessageKey } from "@/lib/i18n/messages";
import { getLocale, getT } from "@/lib/i18n/server";

import type { RestaurantPayoutAccount } from "../types";

export const dynamic = "force-dynamic";

const FILTERS = ["pending", "verified", "rejected", "all"] as const;
type Filter = (typeof FILTERS)[number];

/**
 * Restaurant payout accounts waiting for a check (close-out A5). Masked
 * here; the full number is on each account's page, for finance, and every
 * look is audited. A change is not paid to before 24 hours have passed.
 */
export default async function RestaurantPayoutAccountsPage({ searchParams }: { searchParams: Promise<{ status?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const { status = "pending" } = await searchParams;
  const shown: Filter = FILTERS.find((f) => f === status) ?? "pending";

  let rows: RestaurantPayoutAccount[];

  try {
    ({ items: rows } = await apiPage<RestaurantPayoutAccount>(`/admin/restaurant-kyc/payout-accounts?status=${shown}`));
  } catch (error) {
    return <LoadFailure what={t("rkyc.payoutAccounts")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <Link href="/restaurant-kyc" className="text-sm underline">
        {t("rkyc.title")}
      </Link>
      <h1 className="text-xl font-semibold">{t("rkyc.payoutAccounts")}</h1>

      <nav className="flex gap-3 text-sm">
        {FILTERS.map((s) => (
          <Link key={s} href={`/restaurant-kyc/payout-accounts?status=${s}`} className={s === shown ? "font-semibold underline" : "text-black/70"}>
            {t(`payout.filter.${s}` as MessageKey)}
          </Link>
        ))}
      </nav>

      <Card title={t(`payout.filter.${shown}` as MessageKey)}>
        {rows.length === 0 ? (
          <Empty title={t("payout.none")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("rkyc.restaurant")}</th>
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
                  {row.restaurant?.id ? (
                    <Link href={`/restaurant-kyc/${row.restaurant.id}`} className="underline">
                      {row.restaurant.name ?? "—"}
                    </Link>
                  ) : (
                    "—"
                  )}
                </td>
                <td className="py-2 pr-3">
                  <Link href={`/restaurant-kyc/payout-accounts/${row.id}`} className="underline">
                    {row.label}
                  </Link>
                </td>
                <td className="py-2 pr-3 tabular-nums">{shortDateTime(row.submitted_at, locale)}</td>
                <td className="py-2 pr-3 tabular-nums">{shortDateTime(row.usable_from, locale)}</td>
                <td className="py-2 pr-3">
                  <Pill tone={row.state === "in_use" ? "good" : row.state === "pending" || row.state === "verified_waiting" ? "warn" : "neutral"}>
                    {t(`payout.state.${row.state}` as MessageKey)}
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
