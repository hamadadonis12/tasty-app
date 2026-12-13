import Link from "next/link";
import { redirect } from "next/navigation";

import { ActionForm, Field } from "@/components/action-form";
import { LoadFailure } from "@/components/load-failure";
import { Card, Empty, Pill, Table } from "@/components/ui";
import { ApiError, api, apiPage, shortDateTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import { updateTier } from "@/lib/operations-actions";
import type { LoyaltyTier, ReferralRow } from "@/lib/operations-types";
import { PageHeader } from "@/components/page";

export const dynamic = "force-dynamic";

/**
 * Loyalty tiers and referrals (audit G-127). Explore placements stay on the
 * Promotions page.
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
  let tiers: LoyaltyTier[];
  let referrals: ReferralRow[];

  try {
    [tiers, { items: referrals }] = await Promise.all([
      api<LoyaltyTier[]>("/admin/loyalty-tiers"),
      apiPage<ReferralRow>("/admin/referrals"),
    ]);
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

      <Card title={t("ops.tiers")}>
        <p className="mb-2 text-xs text-black/65">{t("ops.tiersNote")}</p>
        <div className="space-y-2">
          {tiers.map((tier) => (
            <ActionForm key={tier.id} action={updateTier} submitLabel={t("common.save")}>
              <input type="hidden" name="tier" value={tier.id} />
              <Field label={t("ops.nameEn")} name="name_en" defaultValue={tier.name_en} />
              <Field label={t("ops.nameFr")} name="name_fr" defaultValue={tier.name_fr} />
              <Field label={t("ops.fromPoints")} name="min_points" type="number" defaultValue={tier.min_points} />
              <Field label={t("ops.earnPercent")} name="earn_multiplier_percent" type="number" defaultValue={tier.earn_multiplier_percent} />
            </ActionForm>
          ))}
        </div>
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
