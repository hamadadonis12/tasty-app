import Link from "next/link";
import { redirect } from "next/navigation";

import { LoadFailure } from "@/components/load-failure";
import { Card, Empty, Pill, Table } from "@/components/ui";
import { ApiError, apiPage, shortDateTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import type { ReferralRow } from "@/lib/operations-types";
import { PageHeader } from "@/components/page";

export const dynamic = "force-dynamic";

/**
 * Referrals (audit G-127). Explore placements stay on the Promotions page;
 * loyalty tiers moved to Points rules with the other points settings
 * (TastyLife Plus package).
 *
 * Discount codes used to be made here and on Vouchers, two screens for the
 * same codes (staging report, S21). They are on Vouchers only now; an old
 * link here for one customer (`?customer=<id>`) is sent there.
 */
export default async function GrowthPage({ searchParams }: { searchParams?: Promise<{ customer?: string }> } = {}) {
  const t = await getT();
  const locale = await getLocale();
  const forCustomer = (await searchParams)?.customer ?? "";
  if (/^[0-9a-f-]{36}$/i.test(forCustomer)) redirect(`/vouchers?customer=${forCustomer}#new-code`);
  let referrals: ReferralRow[];

  try {
    ({ items: referrals } = await apiPage<ReferralRow>("/admin/referrals"));
  } catch (error) {
    return <LoadFailure what={t("ops.growth")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }


  return (
    <>
      <PageHeader title={t("ops.growth")} description={t("desc.growth")} />

      {/* Discount codes live on Vouchers only (staging report, S21). */}
      <Card title={t("ops.discountCodes")}>
        <p className="text-sm">
          {t("growth.codesMoved")}{" "}
          <Link href="/vouchers" className="font-medium underline">
            {t("nav.vouchers")}
          </Link>
        </p>
      </Card>

      {/* Tiers are set with the other points rules (TastyLife Plus package). */}
      <Card title={t("ops.tiers")}>
        <p className="text-sm">
          {t("growth.tiersMoved")}{" "}
          <Link href="/points-rules" className="font-medium underline">
            {t("nav.pointsRules")}
          </Link>
        </p>
      </Card>

      <Card title={t("ops.referrals")}>
        {referrals.length === 0 ? (
          <Empty title={t("ops.noReferrals")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("ops.referrer")}</th>
                <th className="py-2 pr-3">{t("ops.referee")}</th>
                <th className="py-2 pr-3">{t("ops.status")}</th>
                <th className="py-2 pr-3">{t("ops.when")}</th>
              </tr>
            }
          >
            {referrals.map((r) => (
              <tr key={r.id}>
                <td className="py-2 pr-3">{r.referrer}</td>
                <td className="py-2 pr-3">{r.referee}</td>
                <td className="py-2 pr-3">
                  {r.status === "rewarded" ? (
                    <Pill tone="good">{t("ops.rewarded", { points: r.reward_points })}</Pill>
                  ) : r.status === "void" ? (
                    <Pill tone="neutral">{t("ops.notRewarded")}{r.void_code ? ` · ${r.void_code}` : ""}</Pill>
                  ) : (
                    <Pill tone="info">{t("ops.waitingFirstOrder")}</Pill>
                  )}
                </td>
                <td className="py-2 pr-3">{shortDateTime(r.created_at, locale)}</td>
              </tr>
            ))}
          </Table>
        )}
      </Card>
    </>
  );
}
